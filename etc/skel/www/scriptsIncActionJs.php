<?php
/** ActionJs helpers. Loaded by scriptsInc.php; never require a part directly. */

if (!function_exists('pmssActionScriptJs')) {
/** Shared browser actions stay in a guiv-delivered PHP file (ADR 0022). */
function pmssActionScriptJs(): string {
 $js = <<<'JS'
/* Shared customer-panel action helpers. Loaded after jQuery. */
var pmssActionNoticeTimer = null;
var pmssMediaStackPollTimer = null;
/* App state words, shared by the Welcome tiles and the panel tab bar: state => [word, tone], tone run / warn / bad, or none for an app managed or switched off by the customer. */
var pmssAppStateWords = {'running': ['Running', 'run'], 'installing': ['Setting up', 'warn'], 'not-running': ['Not running', 'warn'],
    'stopped': ['Stopped', 'warn'], 'not secured': ['Needs a login', 'warn'], 'gave up': ['Gave up', 'bad'], 'failed': ['Failed', 'bad'], 'off': ['Off', ''], 'self-run': ['Managed by you', '']};
/* Tell the panel around this page what state the apps are in; the tab bar marks the ones that need attention. */
function pmssAppsStatePost(apps, attention) {
    if (window.parent === window || !apps || typeof apps !== 'object') return;
    var out = {};
    for (var id in apps) if (Object.prototype.hasOwnProperty.call(apps, id) && apps[id] && pmssAppStateWords[apps[id].state]) out[id] = pmssAppStateWords[apps[id].state];
    var message = {type: 'pmss:apps-state', apps: out};
    if (typeof attention === 'string') message.attention = attention;
    try { window.parent.postMessage(message, location.origin); } catch (e) {}
}

function pmssShowActionNotice(message, isError) {
    var notice = $('#pmss-action-notice');
    if (notice.length === 0) {
        alert(message);
        return;
    }

    notice.stop(true, true);
    notice.toggleClass('pmss-error', !!isError);

    notice.text(message).fadeIn('fast');

    if (pmssActionNoticeTimer !== null) {
        window.clearTimeout(pmssActionNoticeTimer);
    }

    pmssActionNoticeTimer = window.setTimeout(function() {
        notice.fadeOut('slow');
    }, 3200);
}

function pmssSetActionLoading(button, isLoading) {
    var actionButton = $(button);
    var indicator = actionButton.next('.pmss-action-loading');
    actionButton.prop('disabled', !!isLoading);

    if (isLoading) {
        if (indicator.length === 0) {
            indicator = $('<span class="pmss-action-loading" aria-live="polite">&#8987; Working...</span>');
            actionButton.after(indicator);
        }
        indicator.show();
        return;
    }

    indicator.hide();
}

function pmssActionRequest(action, passwordValue) {
    var deferred = $.Deferred();
    var request = {
        url: action.url,
        cache: false,
        data: action.data || null,
        type: action.type || 'POST',
        headers: {'X-Requested-With': 'XMLHttpRequest'},
        success: function(payload) {
            deferred.resolve(payload);
        },
        error: function(xhr) {
            if (xhr.status === 428 && action.passwordField) {
                var password = window.prompt('Set a separate qBittorrent WebUI password and keep it for future logins.');
                if (password !== null) {
                    pmssActionRequest(action, password).done(function(payload) {
                        deferred.resolve(payload);
                    }).fail(function(retryXhr, cancelled) {
                        deferred.reject(retryXhr, cancelled);
                    });
                } else {
                    deferred.reject(xhr, true);
                }
                return;
            }
            deferred.reject(xhr, false);
        }
    };
    if (action.dataType) request.dataType = action.dataType;
    if (action.headers) $.extend(request.headers, action.headers);
    if (action.passwordField && passwordValue !== undefined) {
        request.type = 'POST';
        request.data = $.extend({}, action.data || {});
        request.data[action.passwordField] = passwordValue;
    }
    $.ajax(request);
    return deferred.promise();
}

function pmssRunAction(button, url, successMessage, shouldReload, pendingMessage, passwordFieldName, passwordValue) {
    pmssSetActionLoading(button, true);
    if (pendingMessage) pmssShowActionNotice(pendingMessage, false);

    var action = {
        url: url,
        passwordField: passwordFieldName || (url.indexOf('qbittorrent.php') === 0 ? 'qbittorrentPassword' : '')
    };
    pmssActionRequest(action, passwordValue).done(function() {
        pmssSetActionLoading(button, false);
        if (successMessage) pmssShowActionNotice(successMessage, false);
        if (shouldReload) window.setTimeout(function() { location.reload(true); }, 900);
    }).fail(function(xhr, cancelled) {
        pmssSetActionLoading(button, false);
        if (!cancelled) pmssShowActionNotice('Action failed. Please try again in a moment.', true);
    });
}

function pmssMediaStackPollSchedule(delay) {
    if (pmssMediaStackPollTimer !== null) {
        window.clearTimeout(pmssMediaStackPollTimer);
        pmssMediaStackPollTimer = null;
    }

    if (delay > 0) {
        pmssMediaStackPollTimer = window.setTimeout(pmssMediaStackStatusRefresh, delay);
    }
}

function pmssMediaStackApply(payload) {
    var panel = $('#pmss-media-stack-status');
    var button = $('#pmss-media-stack-start');
    var recoveryButton = $('#pmss-media-stack-recovery');

    if (panel.length > 0 && payload && payload.html) {
        panel.html(payload.html);
    }

    if (button.length > 0 && payload) {
        button.prop('disabled', !payload.canStart);
    }

    if (recoveryButton.length > 0 && payload) {
        recoveryButton.prop('disabled', !payload.canRestart).toggle(!!payload.canRestart);
    }

    pmssMediaStackPollSchedule(payload && payload.poll ? 4000 : 0);
}

function pmssMediaStackStatusRefresh() {
    if ($('#pmss-media-stack-status').length === 0) {
        pmssMediaStackPollSchedule(0);
        return;
    }

    $.ajax({
        url: 'mediaStack.php?action=status',
        dataType: 'json',
        cache: false,
        success: function(payload) {
            pmssMediaStackApply(payload);
        }
    });
}

function pmssMediaStackAction(button, action, pendingMessage, failureMessage) {
    pmssSetActionLoading(button, true);
    pmssShowActionNotice(pendingMessage, false);

    $.ajax({
        url: 'mediaStack.php?action=' + action,
        type: 'POST',
        dataType: 'json',
        cache: false,
        headers: {'X-Requested-With': 'XMLHttpRequest'},
        success: function(payload) {
            pmssSetActionLoading(button, false);
            pmssMediaStackApply(payload);
            if (payload && payload.message) {
                pmssShowActionNotice(payload.message, false);
            }
            if (typeof window.pmssAppsActionComplete === 'function') window.pmssAppsActionComplete();
        },
        error: function(xhr) {
            pmssSetActionLoading(button, false);
            if (xhr && xhr.responseText) {
                pmssMediaStackStatusRefresh();
            }
            pmssShowActionNotice(failureMessage, true);
        }
    });
}

function pmssMediaStackStart(button) {
    pmssMediaStackAction(button, 'start', 'Starting media stack install...', 'Media stack install could not be started from the panel.');
}

function pmssMediaStackSecureApp(button, app) {
    if (!/^[a-z0-9-]+$/.test(app)) {
        pmssShowActionNotice('Unknown media-stack app.', true);
        return;
    }

    pmssSetActionLoading(button, true);
    pmssShowActionNotice('Securing media-stack app...', false);
    $.ajax({
        url: 'mediaStack.php',
        type: 'POST',
        dataType: 'json',
        cache: false,
        headers: {'X-Requested-With': 'XMLHttpRequest'},
        data: {action: 'confirm-secure-' + app},
        success: function(payload) {
            pmssSetActionLoading(button, false);
            pmssMediaStackApply(payload);
            if (payload && payload.message) {
                pmssShowActionNotice(payload.message, false);
            }
            if (typeof window.pmssAppsActionComplete === 'function') window.pmssAppsActionComplete();
        },
        error: function() {
            pmssSetActionLoading(button, false);
            pmssMediaStackStatusRefresh();
            pmssShowActionNotice('Media-stack app auth could not be configured from the panel.', true);
        }
    });
}
var pmssAppsBusy = {};
function pmssAppsStatusUrl() { return $('.pmss-apps-section').attr('data-status-url'); }
var pmssAppsRefreshTimer;
/* Enable Open only after the browser can reach the same route the customer will use. */
function pmssAppsRoutesCheck() {
    $('button[data-app-route]').each(function() {
        var button = $(this), url = button.attr('data-app-route');
        if (button.data('checking')) return;
        button.data('checking', true);
        var enable = function() {
            button.replaceWith($('<a target="_blank" rel="noopener"></a>').attr('class', button.attr('class')).html(button.html()).attr('href', button.attr('data-app-href') || url));
        };
        $.ajax({url: url, type: 'GET', dataType: 'text', cache: false, timeout: 5000}).done(enable).fail(function(xhr) {
            /* The app answered with its own refusal (its login): the route works. A missing route (404), an app not
               listening (5xx) or no answer at all keeps Open waiting. */
            if (xhr && xhr.status >= 400 && xhr.status < 500 && xhr.status !== 404) { enable(); return; }
            button.data('checking', false);
            window.setTimeout(function() { if ($.contains(document, button[0])) pmssAppsRoutesCheck(); }, 2000);
        });
    });
}
function pmssAppsUpdatingResponse(xhr) {
    if (!xhr || xhr.status !== 503 || !xhr.responseJSON || xhr.responseJSON.updating !== true) return false;
    window.clearTimeout(pmssAppsRefreshTimer);
    $('.pmss-apps-section .row').each(function() {
        var notice = $(this).find('.row-error');
        if (!notice.length) notice = $('<div class="row-error" role="alert"></div>').appendTo(this);
        notice.text(xhr.responseJSON.message);
    });
    return true;
}
function pmssAppsRefresh(callback) {
    window.clearTimeout(pmssAppsRefreshTimer);
    $.getJSON(pmssAppsStatusUrl(), function(payload) {
        pmssAppsStatePost(payload.apps);
        var media = $('#pmss-media-apps'), wasInstalling = media.attr('data-installing') === '1';
        if (payload.poll || wasInstalling || !payload.installed) media.html(payload.mediaHtml);
        media.attr('data-installing', payload.poll ? '1' : '0');
        if (payload.poll || !payload.installed || !payload.canRestart) $('#pmss-start-all').remove();
        else if (!$('#pmss-start-all').length) $('.pmss-apps-section .section-actions').html('<button type="button" class="b" id="pmss-start-all" data-bulk-action="start-stopped">Start all stopped</button>');
        $.each(payload.rows || {}, function(id, html) {
            if (pmssAppsBusy[id]) return;
            var oldRow = $('.pmss-apps-section [data-app="' + id + '"]');
            if (oldRow.length) {
                var oldLog = oldRow.find('.row-log');
                var replacement = $(html);
                if (!oldLog.prop('hidden')) replacement.find('.row-log').html(oldLog.html()).prop('hidden', false);
                oldRow.replaceWith(replacement);
            }
        });
        pmssAppsRoutesCheck();
        if (callback) callback(payload);
        pmssAppsRefreshTimer = window.setTimeout(pmssAppsRefresh, payload.poll ? 5000 : 10000);
    }).fail(function(xhr) {
        if (!pmssAppsUpdatingResponse(xhr)) pmssAppsRefreshTimer = window.setTimeout(pmssAppsRefresh, 10000);
    });
}
function pmssAppsWait(id, desired, deadline) {
    window.setTimeout(function() {
        $.getJSON(pmssAppsStatusUrl(), function(payload) {
            var row = $('[data-app="' + id + '"]');
            var state = payload.apps && payload.apps[id] && payload.apps[id].state;
            if (state === desired || Date.now() >= deadline) {
                pmssAppsBusy[id] = false;
                if (payload.rows && payload.rows[id]) row.replaceWith(payload.rows[id]);
                pmssAppsRoutesCheck();
                if (state !== desired) $('[data-app="' + id + '"] .row-error').text('Status did not settle in time. Check the app log.');
            } else {
                pmssAppsWait(id, desired, deadline);
            }
        }).fail(function(xhr) {
            if (pmssAppsUpdatingResponse(xhr)) {
                pmssAppsBusy[id] = false;
                $('[data-app="' + id + '"] .row-progress').text('');
                $('[data-app="' + id + '"] button').prop('disabled', false);
            } else if (Date.now() < deadline) pmssAppsWait(id, desired, deadline);
            else { pmssAppsBusy[id] = false; $('[data-app="' + id + '"] .row-error').text('Could not read app status.'); }
        });
    }, 2000);
}
function pmssAppsAct(button, id, action) {
    var row = $(button).closest('.row'), kind = id === 'rtorrent' ? 'rtorrent' : (id === 'lighttpd' ? 'web' : (pmssManagedAppEndpoints[id] ? 'managed' : 'media'));
    if (action === 'log') { $.getJSON(pmssAppsStatusUrl().replace('status=1', 'log=' + encodeURIComponent(id)), function(payload) { row.find('.row-log').html(payload.html || 'No log available.').prop('hidden', false); }); return; }
    if (id === 'rtorrent' && action === 'stop' && !window.confirm('Stop rTorrent? All your torrents stop seeding until you start it again.')) return;
    if (action === 'secure') { if (!window.confirm('Secure this app with its default login?')) return; pmssMediaStackSecureApp(button, id); return; }
    var endpoint = kind === 'media' ? 'mediaStack.php?action=app-' + action : (kind === 'rtorrent' ? 'rtorrentRestart.php?action=' + action : (kind === 'web' ? 'lighttpdRestart.php?action=confirm-restart' : pmssManagedAppEndpoints[id] + (pmssManagedAppEndpoints[id].indexOf('?') >= 0 ? '&action=' : '?action=') + action));
    var desired = action === 'stop' || action === 'disable' ? 'off' : 'running';
    pmssAppsBusy[id] = true;
    row.find('.row-error').text(''); row.find('.row-progress').text(action === 'stop' || action === 'disable' ? 'Stopping…' : 'Starting…');
    row.find('button').prop('disabled', true);
    pmssActionRequest({url:endpoint, data:kind === 'media' ? {app:id} : null, passwordField:id === 'qBittorrent' ? 'qbittorrentPassword' : ''}).done(function() {
        if (kind === 'web') { pmssAppsBusy[id] = false; row.find('.row-progress').text('Restart requested.'); row.find('button').prop('disabled', false); return; }
        pmssAppsWait(id, desired, Date.now() + (pmssManagedAppWaitSeconds[id] || 60) * 1000);
    }).fail(function(xhr, cancelled) {
        pmssAppsBusy[id] = false; row.find('.row-progress').text(''); row.find('button').prop('disabled', false);
        if (!cancelled) row.find('.row-error').text((xhr.responseJSON && xhr.responseJSON.message) || 'Action failed. Please try again.');
    });
}
$(document).on('click', '.row[data-app] button[data-action]', function() { pmssAppsAct(this, $(this).closest('.row').attr('data-app'), $(this).attr('data-action')); });
$(document).on('click', '#pmss-start-all[data-bulk-action]', function() {
    pmssMediaStackAction(this, $(this).attr('data-bulk-action'), 'Starting stopped apps…', 'Could not start stopped apps.');
});
function pmssAppsRestartAll(button) {
    $(button).prop('disabled', true);
    $.getJSON(pmssAppsStatusUrl(), function(status) {
        var actions = [], failures = 0, apps = status.apps || {};
        if (apps.rtorrent && apps.rtorrent.state !== 'off') actions.push({url:'rtorrentRestart.php?action=restart'});
        $.each(pmssManagedAppEndpoints, function(id, endpoint) {
            if (apps[id] && apps[id].state !== 'off' && apps[id].state !== 'installing') actions.push({url:endpoint + (endpoint.indexOf('?') >= 0 ? '&action=restart' : '?action=restart'), passwordField:id === 'qBittorrent' ? 'qbittorrentPassword' : ''});
        });
        if (status.installed && status.canRestart && $('#pmss-start-all').length) actions.push({url:'mediaStack.php?action=start-stopped'});
        if (apps.lighttpd) actions.push({url:'lighttpdRestart.php?action=confirm-restart'});
        function next() {
            if (!actions.length) {
                $(button).prop('disabled', false);
                pmssShowActionNotice(failures ? 'Some restart requests failed.' : 'Restart requests sent.', !!failures);
                pmssAppsRefresh();
                return;
            }
            pmssActionRequest(actions.shift()).done(next).fail(function() { failures++; next(); });
        }
        next();
    }).fail(function() { $(button).prop('disabled', false); pmssShowActionNotice('Could not read current app status.', true); });
}
window.pmssAppsActionComplete = function() { pmssAppsRefresh(); };
$(function() { pmssAppsRoutesCheck(); if ($('.pmss-apps-section').length) pmssAppsRefreshTimer = window.setTimeout(pmssAppsRefresh, 10000); });
JS;
 $maps = array('pmssManagedAppEndpoints' => array(), 'pmssManagedAppWaitSeconds' => array(), 'pmssManagedAppConsent' => array());
 $catalog = require __DIR__.'/toggleAppCatalog.php';
 foreach (pmssCustomerManagedAppDefinitions() as $id => $row) {
  $maps['pmssManagedAppEndpoints'][$id] = $row['endpoint'];
  $maps['pmssManagedAppWaitSeconds'][$id] = $row['waitSeconds'] ?? (isset($catalog[$id]) ? 120 : 60);
  if (isset($row['consent'])) $maps['pmssManagedAppConsent'][$id] = $row['consent'];
 }
 $prefix = '';
 foreach ($maps as $name => $map) $prefix .= 'var '.$name.' = '.json_encode($map, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).";\n";
 return $prefix.$js."\n";
}
}
