// Flat config. Lints the readable sources in assets/js only: the .min.js siblings are
// build output and are regenerated, never edited (see Support\Assets and CODING_STANDARDS.md).
module.exports = [
	{
		files: [ 'assets/js/**/*.js' ],
		ignores: [ 'assets/js/**/*.min.js' ],
		languageOptions: {
			// ES2020, which is what the sources actually use: 19 optional chains, 4 nullish
			// coalescing operators, 38 async/await and spread syntax across booking, storefront,
			// reputation and hybrid-owner. There is no transpile step, so this is the plugin's
			// real browser baseline -- Chrome 80+, Safari 13.1+, Firefox 72+ (early 2020).
			// Raising a feature above this line without checking that baseline is a bug.
			ecmaVersion: 2020,
			sourceType: 'script',
			globals: {
				window: 'readonly', document: 'readonly', navigator: 'readonly',
				location: 'readonly', history: 'readonly', console: 'readonly',
				fetch: 'readonly', FormData: 'readonly', URLSearchParams: 'readonly',
				URL: 'readonly', Headers: 'readonly', Request: 'readonly', Response: 'readonly',
				setTimeout: 'readonly', clearTimeout: 'readonly', setInterval: 'readonly',
				clearInterval: 'readonly', requestAnimationFrame: 'readonly',
				localStorage: 'readonly', sessionStorage: 'readonly',
				alert: 'readonly', confirm: 'readonly', Intl: 'readonly',
				CustomEvent: 'readonly', Event: 'readonly', MutationObserver: 'readonly',
				IntersectionObserver: 'readonly', AbortController: 'readonly',
				Image: 'readonly', atob: 'readonly', btoa: 'readonly',
				TextEncoder: 'readonly', Uint8Array: 'readonly', Promise: 'readonly',
				self: 'readonly', caches: 'readonly', clients: 'readonly',
				registration: 'readonly', ServiceWorkerGlobalScope: 'readonly',
				Notification: 'readonly', ResizeObserver: 'readonly',
				WebSocket: 'readonly', Blob: 'readonly', FileReader: 'readonly',
				matchMedia: 'readonly', getComputedStyle: 'readonly', crypto: 'readonly',
				TextDecoder: 'readonly', File: 'readonly', DOMParser: 'readonly',
				wp: 'readonly', jQuery: 'readonly', ajaxurl: 'readonly'
			}
		},
		linterOptions: { reportUnusedDisableDirectives: true },
		rules: {
			// Real-bug rules. The browser bundle is vanilla ES5-compatible JS on purpose
			// (no build step, no framework), so style rules are deliberately absent:
			// this config exists to catch mistakes, not to reformat.
			'no-undef': 'error',
			'no-unused-vars': [ 'warn', { args: 'none', caughtErrors: 'none', varsIgnorePattern: '^_' } ],
			'no-redeclare': 'error',
			'no-dupe-keys': 'error',
			'no-dupe-args': 'error',
			'no-duplicate-case': 'error',
			'no-unreachable': 'error',
			'no-fallthrough': 'error',
			'no-cond-assign': 'error',
			'no-constant-condition': [ 'error', { checkLoops: false } ],
			'no-empty': [ 'error', { allowEmptyCatch: true } ],
			'no-self-compare': 'error',
			'no-sparse-arrays': 'error',
			'use-isnan': 'error',
			'valid-typeof': 'error',
			'no-implied-eval': 'error',
			'no-eval': 'error',
			'no-new-func': 'error',
			'no-with': 'error',
			'no-shadow-restricted-names': 'error',
			'no-global-assign': 'error',
			eqeqeq: [ 'warn', 'smart' ]
		}
	}
];
