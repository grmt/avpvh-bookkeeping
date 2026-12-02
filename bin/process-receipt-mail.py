#!/usr/bin/env python3
"""Read mailed-in receipt photos over read-only IMAP and add them to member drafts."""
import argparse
import base64
import datetime as dt
from email import policy
from email.parser import BytesParser
from email.utils import getaddresses
import fcntl
import hashlib
import imaplib
import json
import os
from pathlib import Path
import re
import ssl
import subprocess
import sys
from zoneinfo import ZoneInfo

# Canonical allowlist lives in AVBK_Reimbursements::ALLOWED_MIMES (includes/class-reimbursements.php).
ALLOWED_MIMES = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/webp': 'webp',
    'image/heic': 'heic',
    'image/heif': 'heif',
    'application/pdf': 'pdf',
}
ALLOWED_EXTS = {'jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'pdf'}
MAX_ATTACHMENT_BYTES = 25 * 1024 * 1024
MAX_TOTAL_ATTACHMENT_BYTES = 30 * 1024 * 1024
MAX_MESSAGE_BYTES = 35 * 1024 * 1024
MAX_ATTACHMENTS = 10
MIN_INLINE_IMAGE_BYTES = 8 * 1024
MAX_MESSAGES_PER_RUN = 50
MAX_STATE_ENTRIES = 2000
MAX_RETRIES = 3
RESULT_MARKER = 'AVBK_RECEIPT_RESULT:'
IMAP_MONTHS = ('Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec')
O_NOFOLLOW = getattr(os, 'O_NOFOLLOW', 0)

AUTOMATED_PRECEDENCES = {'bulk', 'junk', 'list', 'auto_reply', 'auto-reply'}
AUTOMATED_LOCAL_PARTS = {'mailer-daemon', 'postmaster', 'noreply', 'no-reply', 'donotreply', 'do-not-reply'}

WORKER = r'''
$p = json_decode(file_get_contents('php://stdin'), true, 512, JSON_THROW_ON_ERROR);
$op = (string) ($p['operation'] ?? '');
if ($op === 'ingest') {
    $res = AVBK_Receipt_Inbox::ingest_from_cli($p);
    echo "\nAVBK_RECEIPT_RESULT:" . wp_json_encode($res) . "\n";
    return;
}
if ($op === 'status') {
    AVBK_Receipt_Inbox::save_status((array) ($p['status'] ?? []));
    echo "\nAVBK_RECEIPT_RESULT:{}\n";
    return;
}
throw new RuntimeException('Unknown receipt inbox operation');
'''


def private_write(path: Path, data: bytes) -> None:
    if path.is_symlink():
        raise RuntimeError('Private path is a symlink')
    tmp = path.with_suffix(path.suffix + '.tmp')
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'wb') as stream:
        stream.write(data)
    os.replace(tmp, path)


def open_private_lock(path: Path):
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_APPEND | O_NOFOLLOW, 0o600)
    return os.fdopen(fd, 'a')


def ensure_private_dir(stage: Path) -> None:
    if stage.is_symlink():
        raise RuntimeError('Receipt mail state directory is a symlink')
    stage.mkdir(mode=0o700, parents=True, exist_ok=True)
    if stage.is_symlink() or (stage.stat().st_mode & 0o077):
        raise RuntimeError('Receipt mail state directory must be private')


def imap_date(day: dt.date) -> str:
    return f'{day.day:02d}-{IMAP_MONTHS[day.month - 1]}-{day.year}'


def quote_imap_folder(folder: str) -> str:
    escaped = folder.replace('\\', '\\\\').replace('"', '\\"')
    return f'"{escaped}"'


def parse_rfc822_size(parts):
    for item in parts or []:
        meta = item[0] if isinstance(item, tuple) and item and isinstance(item[0], bytes) else (item if isinstance(item, bytes) else b'')
        match = re.search(rb'RFC822\.SIZE\s+(\d+)', meta)
        if match:
            return int(match.group(1))
    return None


def normalize_filename(raw_name, mime_type: str, index: int):
    mime = (mime_type or '').strip().lower()
    clean = Path(str(raw_name or '').replace('\\', '/')).name.strip() if raw_name else ''
    ext = Path(clean).suffix.lower().lstrip('.') if clean else ''
    if ext in ALLOWED_EXTS:
        return clean
    inferred = ALLOWED_MIMES.get(mime)
    if not inferred:
        return None
    base = Path(clean).stem if clean else f'bonnetje-{index + 1}'
    base = re.sub(r'[^A-Za-z0-9._-]+', '_', base).strip('._') or f'bonnetje-{index + 1}'
    return f'{base}.{inferred}'


def extract_sender(message) -> str:
    addresses = [addr.strip().lower() for _, addr in getaddresses(message.get_all('From', [])) if addr and '@' in addr]
    return addresses[0] if len(addresses) == 1 else ''


def domains_align(sender_domain: str, auth_domain: str) -> bool:
    s = sender_domain.strip().lower().lstrip('@').rstrip('.')
    a = auth_domain.strip().lower().lstrip('@').rstrip('.')
    if '.' not in s or '.' not in a:
        return False
    return s == a or s.endswith('.' + a) or a.endswith('.' + s)


def sender_authenticated(message, sender: str = '', auth_serv_id=None) -> bool:
    sender = sender or extract_sender(message)
    if not sender or '@' not in sender:
        return False
    sender_domain = sender.split('@', 1)[1]

    headers = message.get_all('Authentication-Results', [])
    if not headers:
        return False
    # Topmost header is added by the receiving MTA (e.g. mx.google.com).
    top = re.sub(r'\([^)]*\)', ' ', str(headers[0]))
    clauses = [c.strip() for c in top.split(';') if c.strip()]
    if not clauses:
        return False
    if auth_serv_id and clauses[0].split()[0].strip('"\'').lower() != str(auth_serv_id).strip().lower():
        return False

    results = clauses[1:]
    dmarc_fail = False
    spf_fail = False
    dkim_fail = False
    aligned_pass = False

    for clause in results:
        low = clause.lower()
        if re.search(r'\bdmarc\s*=\s*pass\b', low):
            return True
        if re.search(r'\bdmarc\s*=\s*fail\b', low):
            dmarc_fail = True
        if re.search(r'\bspf\s*=\s*(?:fail|softfail)\b', low):
            spf_fail = True
        if re.search(r'\bdkim\s*=\s*fail\b', low):
            dkim_fail = True

        if re.search(r'\bdkim\s*=\s*pass\b', low):
            m = re.search(r'\bheader\.d\s*=\s*([^\s;]+)', low) or re.search(r'\bheader\.i\s*=\s*[^\s@;]*@([^\s;]+)', low)
            if m and domains_align(sender_domain, m.group(1).strip('"\'')):
                aligned_pass = True

        if re.search(r'\bspf\s*=\s*pass\b', low):
            m = re.search(r'\bsmtp\.mailfrom\s*=\s*([^\s;]+)', low)
            if m:
                mailfrom = m.group(1).strip('"\'<>')
                domain = mailfrom.split('@', 1)[1] if '@' in mailfrom else mailfrom
                if domains_align(sender_domain, domain):
                    aligned_pass = True

    if dmarc_fail or spf_fail or dkim_fail:
        return False
    return aligned_pass


def recipient_matches(message, allowed_addresses) -> bool:
    allowed = {a.strip().lower() for a in allowed_addresses if a and '@' in a}
    if not allowed:
        return False
    headers = [str(v) for key in ('To', 'Cc', 'Delivered-To', 'X-Original-To') for v in message.get_all(key, [])]
    recipients = {addr.strip().lower() for _, addr in getaddresses(headers) if addr}
    return bool(recipients & allowed)


def is_automated_message(message, own_addresses) -> bool:
    sender = extract_sender(message)
    if not sender:
        return True
    own = {a.strip().lower() for a in own_addresses if a}
    if sender in own:
        return True
    local = sender.split('@', 1)[0]
    if local in AUTOMATED_LOCAL_PARTS:
        return True
    auto_submitted = str(message.get('Auto-Submitted', '')).strip().lower()
    if auto_submitted and auto_submitted != 'no':
        return True
    precedence = str(message.get('Precedence', '')).strip().lower()
    if precedence in AUTOMATED_PRECEDENCES:
        return True
    if message.get('X-Autoreply') or message.get('X-Autorespond'):
        return True
    return_path = str(message.get('Return-Path', '')).strip()
    if return_path == '<>':
        return True
    return False


def message_id_hash(message) -> str:
    raw = str(message.get('Message-ID', '')).strip().lower()
    return hashlib.sha256(raw.encode('utf-8')).hexdigest() if raw else ''


def extract_attachments(message):
    attachments = []
    seen_hashes = set()
    oversized = 0
    total_bytes = 0

    for part in message.walk():
        if part.is_multipart():
            continue
        ctype = (part.get_content_type() or '').lower()
        disposition = (part.get_content_disposition() or '').lower()
        raw_filename = part.get_filename()

        is_allowed_mime = ctype in ALLOWED_MIMES
        ext = Path(str(raw_filename or '').replace('\\', '/')).suffix.lower().lstrip('.') if raw_filename else ''
        is_allowed_octet = ctype == 'application/octet-stream' and ext in ALLOWED_EXTS
        if not (is_allowed_mime or is_allowed_octet):
            continue

        data = part.get_payload(decode=True)
        if not data:
            continue
        if len(data) > MAX_ATTACHMENT_BYTES or (total_bytes + len(data)) > MAX_TOTAL_ATTACHMENT_BYTES:
            oversized += 1
            continue

        # Inline signature logos and tracking pixels are tiny; real receipt photos are much larger.
        if disposition == 'inline' and ctype.startswith('image/') and len(data) < MIN_INLINE_IMAGE_BYTES:
            continue

        filename = normalize_filename(raw_filename, ctype, len(attachments))
        if not filename:
            continue

        digest = hashlib.sha256(data).hexdigest()
        if digest in seen_hashes:
            continue
        seen_hashes.add(digest)
        total_bytes += len(data)
        attachments.append({
            'filename': filename,
            'encoded': base64.b64encode(data).decode('ascii'),
            'sha256': digest,
        })
        if len(attachments) >= MAX_ATTACHMENTS:
            break

    return attachments, oversized


def parse_worker_output(stdout: str) -> dict:
    for line in reversed(stdout.splitlines()):
        if line.startswith(RESULT_MARKER):
            return json.loads(line[len(RESULT_MARKER):])
    raise RuntimeError('WordPress receipt worker returned no structured result')


def worker_timeout(operation: str, extra: dict) -> int:
    if operation != 'ingest':
        return 120
    count = len(extra.get('attachments', []))
    return min(420, max(180, 60 + count * 35))


def worker(config: dict, operation: str, **extra) -> dict:
    payload = {'operation': operation, **extra}
    command = [
        'docker', 'compose',
        '-f', config.get('compose_file', '/opt/docker/scripts/docker-compose.yml'),
        'run', '-T', '--rm', '--no-deps',
        config.get('wpcli_service', 'wpcli-pvh'),
        'wp', 'eval', WORKER,
    ]
    result = subprocess.run(command, input=json.dumps(payload), capture_output=True, text=True, timeout=worker_timeout(operation, extra))
    if result.returncode != 0:
        raise RuntimeError('WordPress receipt operation failed')
    return parse_worker_output(result.stdout)


def parse_uidvalidity(select_data, status_response=None) -> str:
    chunks = list(select_data or []) + list(status_response or [])
    for item in chunks:
        raw = item.decode('ascii', errors='ignore') if isinstance(item, bytes) else str(item)
        match = re.search(r'UIDVALIDITY\s+(\d+)', raw, re.I)
        if match:
            return match.group(1)
    return ''


def fetch_unseen_messages(config: dict, state: dict, now: dt.datetime):
    profile_path = Path(config['mail_profile'])
    if profile_path.stat().st_mode & 0o077:
        raise RuntimeError('Mailbox credentials must be private')
    profile = json.loads(profile_path.read_text())

    own_addresses = [profile['address']] + list(config.get('aliases', []))
    lookback_days = max(1, int(config.get('lookback_days', 7)))
    since = imap_date(now.date() - dt.timedelta(days=lookback_days))
    folder = profile.get('folder', 'INBOX')
    require_auth = bool(config.get('require_auth', True))
    auth_serv_id = config.get('auth_serv_id')

    collected = []
    skipped_uids = []
    issues = []

    with imaplib.IMAP4_SSL(
        profile.get('host', 'imap.gmail.com'),
        int(profile.get('port', 993)),
        ssl_context=ssl.create_default_context(),
        timeout=25,
    ) as client:
        client.login(profile['username'], profile['password'])
        status, select_data = client.select(quote_imap_folder(folder), readonly=True)
        if status != 'OK':
            raise RuntimeError('Read-only mailbox access failed')
        uidvalidity = parse_uidvalidity(select_data, client.response('UIDVALIDITY')[1])

        seen_uids = set(state.get('processed_uids', [])) if uidvalidity and state.get('uidvalidity') == uidvalidity else set()
        seen_mids = set(state.get('processed_message_ids', []))

        status, ids = client.uid('search', None, 'SINCE', since)
        if status != 'OK':
            raise RuntimeError('Receipt mailbox search failed')
        raw_ids = ids[0] if ids and ids[0] else b''
        uids = [u.decode('ascii') for u in raw_ids.split() if u.decode('ascii') not in seen_uids]
        if len(uids) > MAX_MESSAGES_PER_RUN:
            issues.append(f'More than {MAX_MESSAGES_PER_RUN} new messages waiting; processing first batch')
            uids = uids[:MAX_MESSAGES_PER_RUN]

        header_query = '(RFC822.SIZE BODY.PEEK[HEADER.FIELDS (FROM TO CC DELIVERED-TO X-ORIGINAL-TO MESSAGE-ID AUTO-SUBMITTED PRECEDENCE X-AUTOREPLY X-AUTORESPOND RETURN-PATH AUTHENTICATION-RESULTS)])'
        for uid in uids:
            status, parts = client.uid('fetch', uid, header_query)
            part = next((x for x in (parts or []) if isinstance(x, tuple)), None)
            if status != 'OK' or not part:
                continue
            header = BytesParser(policy=policy.default).parsebytes(part[1])
            mid_hash = message_id_hash(header)
            if mid_hash and mid_hash in seen_mids:
                skipped_uids.append((uid, mid_hash))
                continue
            if not recipient_matches(header, own_addresses) or is_automated_message(header, own_addresses):
                skipped_uids.append((uid, mid_hash))
                continue
            if require_auth and not sender_authenticated(header, auth_serv_id=auth_serv_id):
                issues.append('Unauthenticated sender skipped')
                skipped_uids.append((uid, mid_hash))
                continue
            size = parse_rfc822_size(parts)
            if size is None or size > MAX_MESSAGE_BYTES:
                issues.append('Receipt message exceeded maximum size')
                skipped_uids.append((uid, mid_hash))
                continue

            status, body_parts = client.uid('fetch', uid, '(BODY.PEEK[])')
            raw = next((x[1] for x in (body_parts or []) if isinstance(x, tuple)), None)
            if status != 'OK' or raw is None:
                issues.append('Receipt message could not be read')
                continue

            message = BytesParser(policy=policy.default).parsebytes(raw)
            attachments, oversized = extract_attachments(message)
            if oversized:
                issues.append('One or more receipt attachments exceeded maximum size')
            collected.append({
                'uid': uid,
                'mid_hash': mid_hash,
                'sender': extract_sender(message),
                'attachments': attachments,
                'oversized': oversized,
            })

    return collected, skipped_uids, issues, uidvalidity


def record_seen(state: dict, uidvalidity: str, uid: str, mid_hash: str) -> None:
    if uidvalidity and state.get('uidvalidity') != uidvalidity:
        state['uidvalidity'] = uidvalidity
        state['processed_uids'] = []
        state['failed_uids'] = {}
    if uid:
        uids = list(state.get('processed_uids', []))
        if uid not in uids:
            uids.append(uid)
        state['processed_uids'] = uids[-MAX_STATE_ENTRIES:]
        failed = state.get('failed_uids')
        if isinstance(failed, dict) and uid in failed:
            failed.pop(uid, None)
    if mid_hash:
        mids = list(state.get('processed_message_ids', []))
        if mid_hash not in mids:
            mids.append(mid_hash)
        state['processed_message_ids'] = mids[-MAX_STATE_ENTRIES:]


def record_failure(state: dict, uidvalidity: str, uid: str, mid_hash: str) -> bool:
    if uidvalidity and state.get('uidvalidity') != uidvalidity:
        state['uidvalidity'] = uidvalidity
        state['processed_uids'] = []
        state['failed_uids'] = {}
    failed = state.setdefault('failed_uids', {})
    attempts = int(failed.get(uid, 0)) + 1
    if attempts >= MAX_RETRIES:
        record_seen(state, uidvalidity, uid, mid_hash)
        return True
    failed[uid] = attempts
    return False


def run(config: dict, dry_run: bool = False, worker_fn=worker, fetch_fn=fetch_unseen_messages, now: dt.datetime = None) -> dict:
    now = now or dt.datetime.now(ZoneInfo('Europe/Amsterdam'))
    stage = Path(config['state_dir'])
    ensure_private_dir(stage)
    lock_file = open_private_lock(stage / 'run.lock')
    try:
        fcntl.flock(lock_file, fcntl.LOCK_EX | fcntl.LOCK_NB)
        state_path = stage / 'state.json'
        state = json.loads(state_path.read_text()) if state_path.exists() else {}

        messages, skipped_uids, issues, uidvalidity = fetch_fn(config, state, now)

        if dry_run:
            return {
                'dry_run': True,
                'messages_found': len(messages),
                'attachments_found': sum(len(m['attachments']) for m in messages),
                'skipped': len(skipped_uids),
                'issues': issues,
            }

        if skipped_uids:
            for uid, mid_hash in skipped_uids:
                record_seen(state, uidvalidity, uid, mid_hash)
            private_write(state_path, json.dumps(state).encode('utf-8'))

        processed = 0
        receipts_added = 0
        unknown_senders = 0
        duplicates = 0
        invalid = 0
        quarantined = 0

        for msg in messages:
            try:
                res = worker_fn(
                    config,
                    'ingest',
                    sender=msg['sender'],
                    attachments=[{'filename': a['filename'], 'encoded': a['encoded']} for a in msg['attachments']],
                    oversized=int(msg.get('oversized', 0)),
                )
            except Exception:
                if record_failure(state, uidvalidity, msg['uid'], msg['mid_hash']):
                    quarantined += 1
                    issues.append('Receipt message quarantined after repeated processing failures')
                else:
                    issues.append('Receipt message processing failed; will retry')
                private_write(state_path, json.dumps(state).encode('utf-8'))
                continue

            processed += 1
            receipts_added += int(res.get('added', 0))
            duplicates += int(res.get('duplicate', 0))
            invalid += int(res.get('invalid', 0))
            if res.get('status') == 'unknown_sender':
                unknown_senders += 1
            record_seen(state, uidvalidity, msg['uid'], msg['mid_hash'])
            private_write(state_path, json.dumps(state).encode('utf-8'))

        summary = {
            'last_check': now.isoformat(timespec='seconds'),
            'messages_processed': processed,
            'receipts_added': receipts_added,
            'duplicates': duplicates,
            'invalid': invalid,
            'unknown_senders': unknown_senders,
            'quarantined': quarantined,
            'issues': issues,
        }
        worker_fn(config, 'status', status=summary)
        return summary
    finally:
        lock_file.close()


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', type=Path, required=True)
    parser.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()

    os.umask(0o077)
    if args.config.stat().st_mode & 0o077:
        raise RuntimeError('Receipt mail configuration must be private')
    config = json.loads(args.config.read_text())
    summary = run(config, dry_run=args.dry_run)
    print(json.dumps(summary))


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        # Only the error type: IMAP or WordPress errors may carry private details.
        ts = dt.datetime.now(ZoneInfo('Europe/Amsterdam')).isoformat(timespec='seconds')
        print(f'{ts} Receipt mail import failed ({type(error).__name__}); private details withheld.', file=sys.stderr)
        sys.exit(1)
