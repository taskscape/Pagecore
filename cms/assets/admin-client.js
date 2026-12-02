(function (global) {
  'use strict';

  function create(config, onSessionExpired) {
    config = config || {};
    var token = config.token || '';

    function decode(response) {
      var contentType = response.headers.get('content-type') || '';
      if (contentType.indexOf('application/json') === -1) {
        var error = new Error(response.status === 401 ? 'Your session expired. Sign in again.' : 'The server returned an invalid response.');
        error.status = response.status;
        throw error;
      }
      return response.json().then(function (json) {
        if (!response.ok || !json || json.ok !== true) {
          var error = new Error(json && json.error ? json.error : 'Request failed.');
          error.status = response.status;
          throw error;
        }
        return json;
      });
    }

    function request(action, options) {
      options = options || {};
      var method = options.method || 'POST';
      var query = new URLSearchParams(options.query || {});
      query.set('action', action);
      var sentToken = token;
      var headers = { 'Accept': 'application/json', 'X-CMS-Token': sentToken };
      var body = options.form || null;
      if (!body && options.data) {
        body = new URLSearchParams();
        Object.keys(options.data).forEach(function (key) { body.append(key, options.data[key]); });
      }
      return fetch(config.api + '?' + query.toString(), { method: method, headers: headers, body: method === 'GET' ? null : body, signal: options.signal })
        .then(decode)
        .catch(function (error) {
          var invalidToken = error.status === 403 && error.message === 'Invalid security token.';
          if (onSessionExpired && (error.status === 401 || invalidToken) && sentToken === token) {
            onSessionExpired();
          } else if (!onSessionExpired && options.redirectOnExpired !== false && error.status === 401 && config.login) {
            global.location.href = config.login + '?next=' + encodeURIComponent(global.location.pathname + global.location.search + global.location.hash);
          }
          throw error;
        });
    }

    return {
      get: function (action, query) { return request(action, { method: 'GET', query: query }); },
      post: function (action, data, options) {
        return request(action, { data: data, signal: options && options.signal, redirectOnExpired: options && options.redirectOnExpired });
      },
      upload: function (action, form) { return request(action, { form: form }); },
      refreshSession: function () {
        return fetch(config.login + '?session=1', { cache: 'no-store', headers: { 'Accept': 'application/json' } })
          .then(decode)
          .then(function (session) {
            if (typeof session.token !== 'string' || !/^[a-f0-9]{64}$/.test(session.token)) {
              throw new Error('The server did not return an editing session.');
            }
            token = session.token;
          });
      }
    };
  }

  global.PagecoreAdminClient = { create: create };
})(window);
