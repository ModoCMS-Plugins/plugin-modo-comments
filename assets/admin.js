/* Modo Comments - admin behaviour */
(function () {
    'use strict';

    var l10n = window.ModoCommentsAdminL10n || {};

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function () {
        var selectAll = document.getElementById('mcmt-select-all');
        var checkboxes = document.querySelectorAll('input[name="ids[]"]');
        var bulkForm = document.getElementById('mcmt-bulk-form');

        if (selectAll) {
            selectAll.addEventListener('change', function () {
                checkboxes.forEach(function (checkbox) {
                    checkbox.checked = selectAll.checked;
                });
            });
        }

        checkboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                if (!selectAll) {
                    return;
                }
                var allChecked = true;
                checkboxes.forEach(function (item) {
                    if (!item.checked) {
                        allChecked = false;
                    }
                });
                selectAll.checked = allChecked;
                selectAll.indeterminate = !allChecked && Array.prototype.some.call(checkboxes, function (item) {
                    return item.checked;
                });
            });
        });

        if (bulkForm) {
            bulkForm.addEventListener('submit', function (event) {
                var action = bulkForm.querySelector('[name="mcmt_bulk_action"]');
                var selected = Array.prototype.filter.call(checkboxes, function (item) {
                    return item.checked;
                });

                if (!action || !action.value) {
                    event.preventDefault();
                    window.alert(l10n.apply || 'Select an action.');
                    return;
                }

                if (selected.length === 0) {
                    event.preventDefault();
                    window.alert(l10n.selectOne || 'Select at least one comment.');
                    return;
                }

                if ((action.value === 'delete' || action.value === 'spam' || action.value === 'trash')
                    && !window.confirm(l10n.confirmDelete || 'Are you sure?')) {
                    event.preventDefault();
                }
            });
        }

        document.querySelectorAll('[data-mcmt-confirm]').forEach(function (element) {
            element.addEventListener('click', function (event) {
                var message = element.getAttribute('data-mcmt-confirm') || l10n.confirmDelete || 'Are you sure?';
                if (!window.confirm(message)) {
                    event.preventDefault();
                }
            });
        });
    });
}());
