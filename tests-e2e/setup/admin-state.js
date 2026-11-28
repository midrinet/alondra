const path = require('path');

/**
 * Where the setup project saves the admin's session. Absolute, so the add-on's config, which spreads
 * this one, reads and writes the same file.
 */
const ADMIN_STATE = process.env.CI
  ? '/tmp/playwright-auth/admin.json'
  : path.join(__dirname, '..', '.auth', 'admin.json');

module.exports = { ADMIN_STATE };
