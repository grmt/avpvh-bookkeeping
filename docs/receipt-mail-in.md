# Bonnetjes mailen (e-mail-in)

Leden kunnen foto's (JPG, PNG, WebP, HEIC/HEIF) en pdf's van bonnetjes mailen
naar een daarvoor ingericht adres (bijv. `declaraties@avphilipsvanhorne.nl`).
Het host-script `bin/process-receipt-mail.py` leest de mailbox **read-only**
over IMAP, koppelt de afzender aan een lid in WordPress, voegt elke geldige
bijlage toe aan de concept-declaratie (inclusief OCR en duplicaatcontrole) en
stuurt het lid één bevestigingsmail met een link naar `/leden/beheer/declareren/`.

Onbekende afzenders krijgen nooit een automatisch antwoord (geen backscatter).

## 1. Mailbox aanmaken (Google Workspace)

1. Maak een aparte mailbox aan (bijv. `declaraties@avphilipsvanhorne.nl`).
2. Schakel IMAP en 2-stapsverificatie in voor dat account en maak een
   app-wachtwoord aan.
3. Sla de inloggegevens privé op de host op (buiten webroot en git, `chmod 600`):

```json
{
  "host": "imap.gmail.com",
  "port": 993,
  "folder": "INBOX",
  "address": "declaraties@avphilipsvanhorne.nl",
  "username": "declaraties@avphilipsvanhorne.nl",
  "password": "<app-wachtwoord>"
}
```

## 2. Configuratie op de host (`chmod 600`)

```json
{
  "mail_profile": "/opt/docker/secrets/receipt_imap.json",
  "state_dir": "/var/lib/avbk-receipt-mail",
  "compose_file": "/opt/docker/scripts/docker-compose.yml",
  "wpcli_service": "wpcli-pvh",
  "auth_serv_id": "mx.google.com",
  "lookback_days": 7
}
```

Met `auth_serv_id` vertrouwt het script uitsluitend de bovenste
`Authentication-Results`-header van Google's eigen ontvangende mailserver
(`mx.google.com`), en negeert het eventuele headers van andere relays.

## 3. Testen en inplannen

```bash
python3 bin/process-receipt-mail.py --config /opt/docker/secrets/receipt_mail.json --dry-run
python3 bin/process-receipt-mail.py --config /opt/docker/secrets/receipt_mail.json
```

Plan het script daarna periodiek in (bijv. elke 5 minuten via een systemd-timer
of cronjob). Het script gebruikt een lockfile (`run.lock`) zodat twee runs
elkaar nooit in de weg zitten.

## 4. Adres tonen op het declaratieformulier

Vul het e-mailadres in onder **Boekhouding → Tarieven & Instellingen →
E-mailadres voor bonnetjes**. Pas dan wordt de tip op `/leden/beheer/declareren/`
getoond.
