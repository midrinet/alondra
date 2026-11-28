// @ts-check
// Lints the Playwright suite for what makes it slow or flaky.
const globals = require('globals');
const playwright = require('eslint-plugin-playwright');

const e2eRules = {
  'playwright/missing-playwright-await': 'error',
  'playwright/no-element-handle': 'error',
  'playwright/no-focused-test': 'error',
  'playwright/no-force-option': 'error',
  'playwright/no-networkidle': 'error',
  'playwright/no-page-pause': 'error',
  'playwright/no-standalone-expect': 'error',
  'playwright/no-useless-not': 'error',
  'playwright/no-wait-for-navigation': 'error',
  'playwright/no-wait-for-selector': 'error',
  'playwright/no-wait-for-timeout': 'error',
  'playwright/prefer-web-first-assertions': 'error',
  'playwright/valid-expect': 'error',
  'playwright/valid-expect-in-promise': 'error',
  'playwright/valid-title': 'error',
  // Submitting the login form costs seconds per test; the setup project's saved session is the default.
  'no-restricted-syntax': ['error', {
    selector: "CallExpression[callee.property.name='login'] Property[key.name='force'][value.value=true]",
    message: 'login({ force: true }) submits the login form; drop it to reuse the saved session, or disable with a reason.',
  }],
};

// Globs resolve against the directory of the config ESLint loaded, so the add-on can export this as is.
module.exports = [
  { ignores: ['**/test-results/**', '**/.auth/**'] },
  { linterOptions: { reportUnusedDisableDirectives: 'error' } },
  {
    files: ['tests-e2e/**/*.js', 'playwright.config.js'],
    plugins: { playwright },
    languageOptions: {
      ecmaVersion: 'latest',
      sourceType: 'module',
      globals: { ...globals.node },
    },
    rules: e2eRules,
  },
];
