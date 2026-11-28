const path = require('path');

/**
 * Where the setup project saves the admin's session for the site at baseURL: one file per host and
 * port, so stacks on several localhost ports keep their own. Absolute, so the add-on's config, which
 * spreads this one, reads and writes the same files.
 *
 * @param {string} baseURL
 * @returns {string}
 */
const adminState = (baseURL) => {
  const file = `admin-${new URL(baseURL).host.replace(/[^\w.-]/g, '-')}.json`;
  return process.env.CI ? path.join('/tmp/playwright-auth', file) : path.join(__dirname, '..', '.auth', file);
};

module.exports = { adminState };
