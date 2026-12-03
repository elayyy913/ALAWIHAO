(function () {
    if (window.__appAutoRefreshInitialized) {
        return;
    }
    window.__appAutoRefreshInitialized = true;

    var script = document.currentScript;
    var endpoint = script && script.getAttribute('data-endpoint');
    if (!endpoint) {
        console.error('Auto-refresh endpoint is missing.');
        return;
    }

    var latestVersion = null;
    var refreshPending = false;
    var requestInProgress = false;
    var initialControlStates = new WeakMap();

    function controlState(control) {
        if (control.type === 'checkbox' || control.type === 'radio') {
            return control.checked ? 'checked' : 'unchecked';
        }
        if (control.tagName === 'SELECT' && control.multiple) {
            return Array.prototype.map.call(control.options, function (option) {
                return option.selected ? option.value : null;
            }).filter(function (value) {
                return value !== null;
            }).join('\u0000');
        }
        return control.value;
    }

    function rememberControlState(event) {
        var control = event.target;
        if (control.form && !initialControlStates.has(control)) {
            initialControlStates.set(control, controlState(control));
        }
    }

    function updateFormDirtyState(event) {
        var form = event.target.form;
        if (!form) {
            return;
        }

        var isDirty = Array.prototype.some.call(form.elements, function (control) {
            return initialControlStates.has(control)
                && initialControlStates.get(control) !== controlState(control);
        });
        if (isDirty) {
            form.setAttribute('data-app-refresh-dirty', 'true');
        } else {
            form.removeAttribute('data-app-refresh-dirty');
        }
    }

    function hasOpenModal() {
        var dialogs = document.querySelectorAll('.modal, [role="dialog"]');
        return Array.prototype.some.call(dialogs, function (dialog) {
            var style = window.getComputedStyle(dialog);
            return style.display !== 'none'
                && style.visibility !== 'hidden'
                && dialog.getAttribute('aria-hidden') !== 'true';
        });
    }

    function hasUnsavedWork() {
        var forms = document.forms;
        for (var i = 0; i < forms.length; i++) {
            if (forms[i].getAttribute('data-app-refresh-dirty') === 'true'
                || forms[i].getAttribute('data-app-refresh-submitting') === 'true') {
                return true;
            }
        }
        return false;
    }

    function clearClosedDialogForms(dialog) {
        var style = window.getComputedStyle(dialog);
        if (style.display !== 'none'
            && style.visibility !== 'hidden'
            && dialog.getAttribute('aria-hidden') !== 'true') {
            return;
        }

        var forms = dialog.querySelectorAll('form');
        for (var i = 0; i < forms.length; i++) {
            forms[i].removeAttribute('data-app-refresh-dirty');
            forms[i].removeAttribute('data-app-refresh-submitting');
            Array.prototype.forEach.call(forms[i].elements, function (control) {
                initialControlStates.delete(control);
            });
        }
        reloadWhenSafe();
    }

    function reloadWhenSafe() {
        if (refreshPending && !hasOpenModal() && !hasUnsavedWork()) {
            window.location.reload();
        }
    }

    function checkForUpdates() {
        if (requestInProgress) {
            return;
        }
        if (document.hidden) {
            reloadWhenSafe();
            return;
        }

        requestInProgress = true;
        fetch(endpoint, {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' }
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Update check failed with HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                if (!data.success || typeof data.version !== 'string') {
                    throw new Error(data.error || 'Invalid update-check response.');
                }

                if (latestVersion === null) {
                    latestVersion = data.version;
                } else if (latestVersion !== data.version) {
                    latestVersion = data.version;
                    refreshPending = true;
                }
                reloadWhenSafe();
            })
            .catch(function (error) {
                console.warn('Unable to check for application updates:', error);
            })
            .then(function () {
                requestInProgress = false;
            });
    }

    document.addEventListener('focusin', rememberControlState, true);
    document.addEventListener('input', updateFormDirtyState, true);
    document.addEventListener('change', updateFormDirtyState, true);

    document.addEventListener('submit', function (event) {
        if (event.target && event.target.tagName === 'FORM') {
            event.target.setAttribute('data-app-refresh-submitting', 'true');
        }
    }, true);

    document.addEventListener('reset', function (event) {
        window.setTimeout(function () {
            event.target.removeAttribute('data-app-refresh-dirty');
            event.target.removeAttribute('data-app-refresh-submitting');
            Array.prototype.forEach.call(event.target.elements, function (control) {
                initialControlStates.delete(control);
            });
        }, 0);
    }, true);

    if (window.MutationObserver && document.documentElement) {
        var dialogObserver = new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                var target = mutation.target;
                var dialog = target.matches && target.matches('.modal, [role="dialog"]')
                    ? target
                    : target.closest && target.closest('.modal, [role="dialog"]');
                if (dialog) {
                    clearClosedDialogForms(dialog);
                }
            });
        });
        dialogObserver.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['aria-hidden', 'class', 'hidden', 'style'],
            subtree: true
        });
    }

    window.setInterval(checkForUpdates, 10000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            checkForUpdates();
        }
    });
    checkForUpdates();
})();
