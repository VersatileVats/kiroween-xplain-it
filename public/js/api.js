/* Fetch wrapper for the xplain it! JSON API. Exposes window.Api. */
(function () {
  'use strict';

  // Single place to change where the PHP endpoints live (no trailing slash).
  // Derived from this script's own URL (<app root>/js/api.js -> <app root>/api), so the app
  // works at the domain root or inside a subfolder such as /xplain-it/.
  var API_BASE = (function () {
    var s = document.currentScript && document.currentScript.src;
    if (!s) return '/api';
    return new URL('../api', s).pathname.replace(/\/$/, '');
  })();

  /** Error carrying the server's envelope error text and HTTP status. */
  function ApiError(message, status) {
    this.name = 'ApiError';
    this.message = message;
    this.status = status;
  }
  ApiError.prototype = Object.create(Error.prototype);
  ApiError.prototype.constructor = ApiError;

  function buildUrl(endpoint, params) {
    var qs = new URLSearchParams();
    Object.keys(params || {}).forEach(function (k) {
      var v = params[k];
      if (v !== undefined && v !== null && v !== '') qs.append(k, String(v));
    });
    var s = qs.toString();
    return API_BASE + '/' + endpoint + '.php' + (s ? '?' + s : '');
  }

  /**
   * @param {string} method GET|POST
   * @param {string} endpoint e.g. 'credits' (maps to /api/credits.php)
   * @param {Object} params query-string params
   * @param {Object} [body] JSON body for POST
   * @returns {Promise<*>} envelope.data
   */
  async function request(method, endpoint, params, body, raw) {
    var opts = {
      method: method,
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
    };
    if (raw) {
      // Raw Blob upload: the browser sends the bytes as-is; no JSON content type.
      opts.headers['Content-Type'] = raw.mime;
      opts.body = raw.blob;
    } else if (body !== undefined) {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(body);
    }
    var res;
    try {
      res = await fetch(buildUrl(endpoint, params), opts);
    } catch (e) {
      throw new ApiError('Network error. Please try again.', 0);
    }
    var env = null;
    try { env = await res.json(); } catch (e) { /* non-JSON response */ }
    if (!env || typeof env.ok !== 'boolean') {
      throw new ApiError('Unexpected server response (HTTP ' + res.status + ').', res.status);
    }
    if (!env.ok) {
      throw new ApiError(typeof env.error === 'string' ? env.error : 'Request failed.', res.status);
    }
    return env.data;
  }

  /** Escape text for safe use in HTML strings. Prefer textContent where possible. */
  function escapeHtml(value) {
    return String(value === null || value === undefined ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /** Absolute URL for a stored media path ('uploads/...'), or '' if the path is not acceptable. */
  function mediaUrl(path) {
    if (typeof path !== 'string' || path.indexOf('uploads/') !== 0 || path.indexOf('..') !== -1) return '';
    return new URL(path, document.baseURI).href;
  }

  window.Api = {
    upload: function (endpoint, params, blob, mime) {
      return request('POST', endpoint, params, undefined, { blob: blob, mime: mime });
    },
    mediaUrl: mediaUrl,
    BASE: API_BASE,
    ApiError: ApiError,
    get: function (endpoint, params) { return request('GET', endpoint, params); },
    post: function (endpoint, params, body) { return request('POST', endpoint, params, body || {}); },
    escapeHtml: escapeHtml
  };
})();
