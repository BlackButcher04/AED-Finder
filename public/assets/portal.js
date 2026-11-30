/**
 * AEDFinder portal — progressive enhancement only.
 *
 * Every behaviour here is optional: with JavaScript disabled the portal
 * still works, because each of these guards a failure mode rather than
 * providing a feature. Nothing in this file is required to render or to
 * submit a form.
 */
(function () {
    'use strict';

    /**
     * Confirm a status change that has consequences: closing an alert, or
     * taking an AED out of service so it stops matching new SOS alerts.
     * The form declares which value is dangerous via data-confirm-status.
     */
    document.querySelectorAll('form[data-confirm-status]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            var trigger = form.getAttribute('data-confirm-status');
            var select = form.querySelector('select[name="dispatch_status"], select[name="operational_status"]');

            if (!select || select.value !== trigger) {
                return;
            }

            if (!window.confirm(form.getAttribute('data-confirm') || 'Are you sure?')) {
                event.preventDefault();
            }
        });
    });

    /**
     * Hold a row's Save button inert until its status select differs from
     * the value the page was rendered with. The form declares the guard
     * via data-status-guard, and the markup ships no disabled attribute:
     * with JavaScript off the button still submits exactly as before, so
     * this removes a no-op action rather than a capability.
     */
    document.querySelectorAll('form[data-status-guard]').forEach(function (form) {
        var select = form.querySelector('select[name="operational_status"], select[name="dispatch_status"]');
        var button = form.querySelector('button[type="submit"]');

        if (!select || !button) {
            return;
        }

        var initial = select.value;

        var sync = function () {
            button.disabled = select.value === initial;
        };

        select.addEventListener('change', sync);
        sync();
    });

    /**
     * Prevent a double submission. The button is disabled on the next
     * tick so its name and value still make it into the request.
     */
    document.querySelectorAll('form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }

            var button = form.querySelector('button[type="submit"]');

            if (!button) {
                return;
            }

            window.setTimeout(function () {
                button.disabled = true;
            }, 0);
        });
    });

    /**
     * Show only the role-specific fieldset that matches the selected role.
     * Without JavaScript all three stay visible and the server ignores the
     * blocks that do not belong to the submitted role, so the form still
     * works — it is just longer.
     */
    document.querySelectorAll('[data-role-select]').forEach(function (select) {
        var form = select.closest('form');

        if (!form) {
            return;
        }

        var groups = form.querySelectorAll('[data-role-group]');

        var sync = function () {
            groups.forEach(function (group) {
                group.hidden = group.getAttribute('data-role-group') !== select.value;
            });
        };

        select.addEventListener('change', sync);
        sync();
    });

    /**
     * Warn before leaving a form with unsaved edits. Without this, the
     * per-group settings forms would silently discard a half-finished
     * change when the operator clicks another group.
     */
    document.querySelectorAll('form[data-save-guard]').forEach(function (form) {
        var dirty = false;

        form.addEventListener('input', function () { dirty = true; });
        form.addEventListener('change', function () { dirty = true; });
        form.addEventListener('submit', function () { dirty = false; });

        window.addEventListener('beforeunload', function (event) {
            if (!dirty) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        });
    });
}());
