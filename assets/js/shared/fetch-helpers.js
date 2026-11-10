/**
 * Shared fetch helpers — the single chokepoint for plugin AJAX/REST requests.
 *
 * Every request the plugin makes should go through this module. It exists so
 * four properties hold *by construction* rather than by per-caller discipline:
 *
 *   1. A state-changing request carries a nonce, or it throws before it is sent.
 *   2. A non-2xx response becomes a rejected promise, never a resolved "payload"
 *      that happens to be an error body.
 *   3. The parsed body is a plain JSON object, or it throws.
 *   4. Every request has a DEADLINE — it cannot hang forever (OOS-PERF-02).
 *
 * The 2026-08-12 JS audit (JS-C-01) found this module written but imported by
 * nothing, while ~34 hand-rolled `fetch()` call sites re-derived these
 * concerns. Nonce coverage was complete at the time — but complete *by
 * discipline*, which is why it took a full audit to know, and why it could
 * regress silently. Adopting this module is what makes it structural.
 *
 * @module dpma-fetch-helpers
 * @package
 */

/**
 * Build a REST endpoint URL that is correct under BOTH permalink structures.
 *
 * `rest_url()` returns `…/wp-json/` under pretty permalinks but
 * `…/index.php?rest_route=/` under plain ones. Concatenating
 * `base + 'route?' + params` is only right for the first: under the second the
 * `?` lands inside the `rest_route` value and the query is swallowed into the
 * route (`rest_route=/dpma/v1/search?q=…`), which matches no route and 404s.
 * The route therefore has to be appended to the `rest_route` PARAMETER when the
 * base carries one, and to the PATH otherwise; every query parameter is then a
 * separate `searchParams` entry (JS26-F6-01 / F6-02).
 *
 * @param {string} base     - REST base from a config island (`rest_url()` or `rest_url( 'ns/v1/' )`).
 * @param {string} route    - Route relative to the base (`dpma/v1/search`, or `recently-viewed` when the base already ends in the namespace).
 * @param {Object} [params] - Query parameters. `null` / `undefined` values are skipped.
 * @return {string} Absolute URL.
 */
export function restEndpoint(base, route, params = {}) {
	const url = new URL(String(base), window.location.href);
	const tail = String(route || '').replace(/^\/+/, '');

	const restRoute = url.searchParams.get('rest_route');
	if (null !== restRoute) {
		url.searchParams.set(
			'rest_route',
			restRoute.replace(/\/+$/, '') + '/' + tail
		);
	} else {
		url.pathname = url.pathname.replace(/\/+$/, '') + '/' + tail;
	}

	Object.keys(params || {}).forEach((key) => {
		const value = params[key];
		if (null !== value && undefined !== value) {
			url.searchParams.set(key, String(value));
		}
	});

	return url.href;
}

/**
 * Default request deadline, in milliseconds.
 *
 * OOS-PERF-02. `fetch` has three outcomes, not two: resolve, reject, and NEVER
 * SETTLE. Only the first two have handlers at a typical call site, so a hung
 * upstream, a captive-portal intercept or a sleeping mobile connection leaves a
 * request — and whatever spinner, disabled button or `busy` flag the caller set
 * before it — stuck permanently.
 *
 * 60s, not 8s, and the number is a judgement rather than a default. This
 * chokepoint carries admin operations that are legitimately slow: CSV imports
 * and Dompdf generation. A tight deadline here would convert "slow but
 * working" into "broken", which is a worse failure than the one being fixed.
 * The goal is to bound infinity, not to police latency.
 *
 * Callers doing something genuinely longer should pass an explicit
 * `options.timeout`; `options.timeout = 0` opts out entirely.
 *
 * @type {number}
 */
const DEFAULT_TIMEOUT_MS = 60000;

/**
 * Compose an abort signal that fires on a deadline, on the caller's own signal,
 * or on both.
 *
 * Exported for callers that must keep a raw `Response` and so cannot use an
 * entry point of this module: the setup wizard's classic-script twin and
 * `admin/user-list.js`, and any extension's shared utilities.
 * Handing them a signal gets the deadline property with no change to how they
 * handle failure. A caller that only needs a `{ ok, status }` branch, a
 * `keepalive` request or a body-carried nonce belongs on
 * `fetchResult()` instead, which carries all of those.
 *
 * Hand-composed rather than using `AbortSignal.any()`: that is only Baseline
 * 2024 (Safari 17.4), and this plugin's floor does not justify assuming it.
 *
 * @param {AbortSignal} [callerSignal] - The caller's own signal, if any.
 * @param {number}      [timeoutMs]    - Deadline in ms. 0 disables the deadline.
 * @return {{signal: (AbortSignal|undefined), cleanup: Function}} Signal to pass
 *         to fetch, and a cleanup to call once the request settles — ALWAYS call
 *         it, or the timer stays armed past the request it belonged to.
 */
export function withDeadline(callerSignal, timeoutMs = DEFAULT_TIMEOUT_MS) {
	if (!timeoutMs || typeof AbortController === 'undefined') {
		return { signal: callerSignal, cleanup: () => {} };
	}

	const controller = new AbortController();
	// The deadline aborts WITH a reason so a timeout is distinguishable from a
	// caller-initiated abort: fetch() rejects with the abort reason, so the
	// timeout surfaces as a `TimeoutError` while a superseded request keeps
	// surfacing as the usual `AbortError`. Without a reason both were the same
	// `AbortError`, and the common `if (err.name === 'AbortError') return;`
	// "I superseded it" idiom silently swallowed a 60 s timeout, leaving the
	// caller's busy UI as it was (JS26-F6-21).
	const timer = setTimeout(
		() =>
			controller.abort(
				new DOMException('Request timed out', 'TimeoutError')
			),
		timeoutMs
	);

	let forward;
	if (callerSignal) {
		if (callerSignal.aborted) {
			controller.abort(callerSignal.reason);
		} else {
			forward = () => controller.abort(callerSignal.reason);
			callerSignal.addEventListener('abort', forward, { once: true });
		}
	}

	return {
		signal: controller.signal,
		cleanup: () => {
			clearTimeout(timer);
			if (forward && callerSignal) {
				callerSignal.removeEventListener('abort', forward);
			}
		},
	};
}

/**
 * The body fields that carry a WordPress nonce for admin-ajax / admin-post.
 *
 * One list, used by every entry point that accepts a body-carried nonce, so the
 * nonce policy cannot differ between `fetchJSON()`, `fetchResult()`,
 * `postFormData()` and `postMultipart()`.
 *
 * @type {string[]}
 */
const BODY_NONCE_FIELDS = ['nonce', '_ajax_nonce', '_wpnonce'];

/**
 * RequestInit members a caller may set that the helpers forward unchanged.
 *
 * `keepalive` lets a request outlive the page (a page-leave cancel). The browser
 * caps the bodies of all in-flight keepalive requests at 64 KiB in total and
 * rejects one over the cap; the helper does not check that, so keep keepalive
 * requests body-less or small.
 *
 * @type {string[]}
 */
const FORWARDED_INIT = ['keepalive'];

/**
 * Whether a body is a FormData / URLSearchParams carrying a non-empty nonce field.
 *
 * Only the `BODY_NONCE_FIELDS` names count. An admin-post form gets one of them
 * from `wp_nonce_field()`'s default (`_wpnonce`).
 *
 * @param {*} body - Request body.
 * @return {boolean} True when the body itself carries a nonce.
 */
function bodyHasNonce(body) {
	const isForm = 'undefined' !== typeof FormData && body instanceof FormData;
	const isParams =
		'undefined' !== typeof URLSearchParams &&
		body instanceof URLSearchParams;
	if (!isForm && !isParams) {
		return false;
	}
	return BODY_NONCE_FIELDS.some((field) => Boolean(body.get(field)));
}

/**
 * Resolve the nonce for a request, or throw when a state-changing request has
 * none.
 *
 * Failing loudly here is deliberate. A missing nonce on a write is either
 * rejected by the server (a confusing runtime failure far from its cause) or,
 * worse, accepted by an endpoint whose own check is absent. Throwing at the
 * call site turns both into an immediate, attributable developer error.
 *
 * A FormData / URLSearchParams body that carries one of `BODY_NONCE_FIELDS`
 * satisfies the check without `options.nonce` — the admin-ajax / admin-post
 * convention. No `X-WP-Nonce` header is sent in that case.
 *
 * @param {string} method     - HTTP method.
 * @param {string} [explicit] - Nonce passed by the caller.
 * @param {*}      [body]     - Request body.
 * @return {string} The nonce for the `X-WP-Nonce` header ('' when there is none
 *         to send: a safe method, or a nonce carried in the body).
 * @throws {Error} If a non-GET/HEAD request has no nonce anywhere.
 */
function resolveNonce(method, explicit, body) {
	const nonce = explicit || '';
	const safe = method === 'GET' || method === 'HEAD';

	if (!nonce && !safe && !bodyHasNonce(body)) {
		throw new Error(
			`dpma: refusing to send a ${method} request without a nonce. ` +
				'Pass options.nonce, or a FormData / URLSearchParams body ' +
				'carrying nonce / _ajax_nonce / _wpnonce.'
		);
	}

	return nonce;
}

/**
 * Build the RequestInit shared by `fetchJSON()` and `fetchResult()`, so the two
 * cannot drift on nonce, headers, credentials, body or deadline.
 *
 * The helper owns `credentials: 'same-origin'`, `Content-Type` (from the body
 * type), `X-WP-Nonce` (from `options.nonce` only), body serialisation and the
 * deadline-composed `signal`. It forwards `FORWARDED_INIT` members and takes no
 * caller headers. Validation (nonce) runs before the deadline timer is armed,
 * so a refusal leaves nothing to clean up.
 *
 * @param {Object} options - fetchJSON() / fetchResult() options.
 * @return {{init: Object, deadline: {signal: (AbortSignal|undefined), cleanup: Function}}}
 *         Init to pass to fetch, and the deadline whose cleanup the caller MUST
 *         run once the request settles.
 */
function buildRequest(options) {
	const {
		method = 'GET',
		nonce,
		body,
		signal,
		timeout,
	} = options;

	// A FormData / URLSearchParams body must NOT carry a JSON Content-Type: the
	// browser sets `multipart/form-data` (boundary included) or
	// `application/x-www-form-urlencoded` itself.
	const isForm = 'undefined' !== typeof FormData && body instanceof FormData;
	const isParams =
		'undefined' !== typeof URLSearchParams &&
		body instanceof URLSearchParams;

	const resolved = resolveNonce(method, nonce, body);
	const headers = {};
	if (!isForm && !isParams) {
		headers['Content-Type'] = 'application/json';
	}
	if (resolved) {
		headers['X-WP-Nonce'] = resolved;
	}

	const deadline = withDeadline(signal, timeout);
	const init = {
		method,
		headers,
		credentials: 'same-origin',
		signal: deadline.signal,
	};
	for (const key of FORWARDED_INIT) {
		if (undefined !== options[key]) {
			init[key] = options[key];
		}
	}
	if (body && method !== 'GET' && method !== 'HEAD') {
		init.body = isForm || isParams ? body : JSON.stringify(body);
	}

	return { init, deadline };
}

/**
 * Parse a fetch response as JSON, validating it is actually an object.
 *
 * WordPress AJAX endpoints normally return `{ success: bool, data: ... }`,
 * but a malformed handler, PHP warning preamble, or HTML error page can
 * produce a non-object root or invalid JSON. Callers should not assume
 * any particular shape — they should still null-check `.data` / `.success`
 * — but having this helper rejects the obviously-wrong cases early.
 *
 * @param {Response} response - Fetch Response object.
 * @return {Promise<Object>} Parsed JSON — guaranteed to be a plain object.
 * @throws {Error} If the body is not valid JSON or is not a plain object.
 */
async function parseJSONResponse(response) {
	let payload;
	try {
		payload = await response.json();
	} catch (err) {
		throw new Error(`Invalid JSON in response (${response.status})`);
	}
	if (
		payload === null ||
		typeof payload !== 'object' ||
		Array.isArray(payload)
	) {
		throw new Error('Unexpected response shape: expected a JSON object');
	}
	return payload;
}

/**
 * Reject when the response is not 2xx, using the server's message if it gave one.
 *
 * The thrown Error carries `status` (HTTP status), `serverMessage` (boolean:
 * whether `message` came from the server rather than the generic fallback) and,
 * when the body is a WP REST error, `code` (e.g. `rest_cookie_invalid_nonce`).
 *
 * @param {Response} response - Fetch Response object.
 * @throws {Error} If the response status is not ok.
 */
async function assertOk(response) {
	if (response.ok) {
		return;
	}

	const body = await parseJSONResponse(response).catch(() => ({}));
	const raw = body.message || (body.data && body.data.message);
	const serverMessage = 'string' === typeof raw ? raw : '';

	const error = new Error(
		serverMessage || `Request failed (${response.status})`
	);
	error.status = response.status;
	// True only when the text came from the server's own response body. When it
	// is false `error.message` is the generic English "Request failed (NNN)"
	// fallback, which a UI should replace with its own translated string rather
	// than show (JS26-F5-08).
	error.serverMessage = Boolean(serverMessage);
	// The REST error code, so a caller (failureKind()) can tell a refused nonce
	// from any other 403.
	error.code = 'string' === typeof body.code ? body.code : '';
	throw error;
}

/**
 * The text a UI should show for a failed request.
 *
 * Returns the server's own message when the rejection carries one
 * (`error.serverMessage`, set by the non-2xx path of every helper here), and the
 * caller's translated `fallback` otherwise, so a network error, timeout or bad
 * body never surfaces the generic English "Request failed (NNN)". Safe to
 * render with `textContent`: server strings are translated and escaped there.
 *
 * @param {*}      error    - The value a request promise rejected with.
 * @param {string} fallback - Translated text for a failure with no server message.
 * @return {string} Message to display.
 */
export function errorText(error, fallback) {
	return error && true === error.serverMessage && error.message
		? error.message
		: fallback;
}

/**
 * REST error code WordPress answers a stale or missing cookie nonce with.
 *
 * @type {string}
 */
const INVALID_NONCE_CODE = 'rest_cookie_invalid_nonce';

/**
 * Classify why a request promise rejected, so every module treats the same
 * failure the same way instead of re-deriving it from `error.status`.
 *
 * - `aborted`: the caller superseded the request (`AbortError`). Not a failure.
 * - `auth`:    401 — the visitor is not logged in.
 * - `session`: the nonce was refused — `rest_cookie_invalid_nonce`, or a 403
 *              with no error code and no message (admin-ajax answers a failed
 *              check_ajax_referer() with a bare `-1`). Retrying cannot succeed
 *              until the page is reloaded, so the UI should say so rather than
 *              "try again".
 * - `server`:  any other HTTP error status, including a 403 that carries its
 *              own code or message (a capability or handler refusal): reloading
 *              cannot fix it, so the UI shows `errorText()` instead.
 * - `network`: no HTTP response — a network error (`TypeError`), the deadline
 *              (`TimeoutError`) or a body that was not a JSON object.
 *
 * @param {*} error - The value a fetchJSON() / postFormData() promise rejected with.
 * @return {'aborted'|'auth'|'session'|'server'|'network'} The failure kind.
 */
export function failureKind(error) {
	if (error && 'AbortError' === error.name) {
		return 'aborted';
	}
	if (error && INVALID_NONCE_CODE === error.code) {
		return 'session';
	}
	const status = error && Number(error.status);
	if (401 === status) {
		return 'auth';
	}
	// A bare 403 is the nonce refusal; a 403 that names itself (`rest_forbidden`,
	// a coded handler refusal, a server message) is a permission refusal that a
	// reload cannot fix.
	if (403 === status && !error.code && true !== error.serverMessage) {
		return 'session';
	}
	return status > 0 ? 'server' : 'network';
}

/**
 * Perform a JSON fetch request with a WP REST nonce.
 *
 * @param {string}                          url                    - The URL to fetch.
 * @param {Object}                          [options]              - Fetch options.
 * @param {string}                          [options.method='GET'] - HTTP method.
 * @param {string}                          [options.nonce]        - WP REST nonce, sent as `X-WP-Nonce`. Required for a state-changing request unless the body carries a nonce field.
 * @param {Object|FormData|URLSearchParams} [options.body]         - Request body: JSON-stringified, or sent as-is when FormData / URLSearchParams (which may carry the nonce as nonce / _ajax_nonce / _wpnonce).
 * @param {boolean}                         [options.keepalive]    - Forwarded to fetch, so the request may outlive the page.
 * @param {AbortSignal}                     [options.signal]       - Abort signal.
 * @param {number}                          [options.timeout]      - Deadline in ms (default DEFAULT_TIMEOUT_MS; 0 disables).
 * @return {Promise<Object>} Parsed JSON response. Rejects on a non-2xx status
 *         (`error.status`, `error.serverMessage`), a bad body, a caller abort
 *         (`AbortError`) or the deadline (`TimeoutError`).
 */
export async function fetchJSON(url, options = {}) {
	const { init, deadline } = buildRequest(options);

	try {
		const response = await fetch(url, init);

		await assertOk(response);

		return await parseJSONResponse(response);
	} finally {
		// finally, not a trailing call: assertOk() and parseJSONResponse()
		// both throw, and an early return past the cleanup leaves the abort
		// timer armed against a request that has already finished.
		deadline.cleanup();
	}
}

/**
 * Perform a request and return the outcome as a VALUE, not an exception.
 *
 * `fetchJSON()` rejects on a non-2xx response, which suits callers that treat a
 * failure as exceptional. Some admin screens deliberately do the opposite:
 * this wraps `fetch` and returns `{ ok, status, data }` so the caller
 * can branch on the status — a 202 meaning "queued", a 429 meaning "cooling
 * down", a 409 carrying a conflict body worth showing the user. That is a
 * coherent design, not an oversight.
 *
 * Migrating those sites onto a throwing helper would invert their error model and
 * force every consumer's branching to be rewritten — restructuring working code to
 * satisfy a rule, which the Fix Classification Gate calls a Patch. So the
 * chokepoint serves the idiom instead: same nonce enforcement, same JSON-shape
 * validation, outcome returned rather than thrown.
 *
 * Only the transport is centralised here. Deciding what a given status *means* is
 * the caller's job and stays with the caller.
 *
 * CONTRACT — what is a value and what is not (JS26-P2-03). Every HTTP outcome,
 * 2xx or not, RESOLVES as `{ ok, status, data }`. A failure that never produced
 * an HTTP response REJECTS and is NOT folded into a value: a network error
 * (`TypeError`), a caller abort (`AbortError`) or the deadline
 * (`TimeoutError`). That is deliberate, not an oversight: a superseded request
 * must not look like a failed one, and callers use the abort rejection to tell
 * the two apart. So "outcome returned rather than thrown" holds for HTTP
 * statuses only; a caller that must re-enable a control or clear a busy state on
 * EVERY outcome needs a `try/catch` (or `.finally()`) around the `await`.
 *
 * @param {string} url       - The URL to fetch.
 * @param {Object} [options] - Same options as fetchJSON().
 * @return {Promise<{ok: boolean, status: number, data: (Object|null)}>} Outcome.
 *         `data` is null when the body was absent or not a JSON object.
 */
export async function fetchResult(url, options = {}) {
	const { init, deadline } = buildRequest(options);

	try {
		const response = await fetch(url, init);
		const data = await parseJSONResponse(response).catch(() => null);

		return { ok: response.ok, status: response.status, data };
	} finally {
		deadline.cleanup();
	}
}

/**
 * Post URL-encoded form data (standard WP AJAX pattern).
 *
 * The nonce travels in the body for admin-ajax, as WP expects — so it is the
 * caller's `data` that must carry it. This helper checks that it is present
 * rather than assuming, for the same reason `fetchJSON` does.
 *
 * @param {string}                 url              - The AJAX URL (admin-ajax.php).
 * @param {Object|URLSearchParams} data             - Form data as key-value pairs.
 * @param {Object}                 [options]        - Options.
 * @param {AbortSignal}            [options.signal] - Abort signal.
 * @return {Promise<Object>} Parsed JSON response (guaranteed object).
 */
export async function postFormData(url, data, options = {}) {
	const body =
		data instanceof URLSearchParams ? data : new URLSearchParams(data);

	if (!bodyHasNonce(body)) {
		throw new Error(
			'dpma: refusing to POST form data without a nonce field ' +
				'(nonce / _ajax_nonce / _wpnonce).'
		);
	}

	const deadline = withDeadline(options.signal, options.timeout);

	try {
		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body,
			signal: deadline.signal,
		});

		await assertOk(response);

		return await parseJSONResponse(response);
	} finally {
		deadline.cleanup();
	}
}

/**
 * Post multipart FormData (for WP AJAX with file-like payloads).
 *
 * @param {string}      url              - The AJAX URL.
 * @param {FormData}    formData         - FormData object.
 * @param {Object}      [options]        - Options.
 * @param {AbortSignal} [options.signal] - Abort signal.
 * @return {Promise<Object>} Parsed JSON response (guaranteed object).
 */
export async function postMultipart(url, formData, options = {}) {
	if (!bodyHasNonce(formData)) {
		throw new Error(
			'dpma: refusing to POST multipart data without a nonce field ' +
				'(nonce / _ajax_nonce / _wpnonce).'
		);
	}

	const deadline = withDeadline(options.signal, options.timeout);

	try {
		const response = await fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			body: formData,
			signal: deadline.signal,
		});

		await assertOk(response);

		return await parseJSONResponse(response);
	} finally {
		deadline.cleanup();
	}
}
