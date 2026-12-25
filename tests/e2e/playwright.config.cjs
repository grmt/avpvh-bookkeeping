// Browser tests for the member pages, on the wp-env site (npm run e2e:env:start,
// then npm run e2e:seed). Shared setup: grmt/wp-plugin-ci's playwright/config.cjs.
const { defineWpConfig } = require('wp-plugin-ci/playwright');

module.exports = defineWpConfig({
	testDir: __dirname,
	port: 8892,
	// avpvh-members sends wp-login.php to its own login page.
	login: 'test-endpoint',
});
