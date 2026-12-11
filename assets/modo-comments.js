/* Modo Comments - frontend behaviour (progressive enhancement) */
(function () {
    'use strict';

    var l10n = window.ModoCommentsL10n || {};

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function () {
        var form = document.getElementById('modo-comment-form');
        if (!form) {
            return;
        }

        var parentInput = form.querySelector('[data-modo-parent-input]');
        var textarea = form.querySelector('textarea[name="content"]');
        var counter = form.querySelector('[data-modo-counter-value]');
        var maxLength = parseInt(window.ModoCommentsMaxLength || '0', 10);
        var replyNotice = null;

        function updateCounter() {
            if (textarea && counter) {
                counter.textContent = String(textarea.value.length);
            }
        }

        if (textarea) {
            textarea.addEventListener('input', updateCounter);
            updateCounter();
        }

        function setParent(id, name) {
            if (!parentInput) {
                return;
            }

            parentInput.value = String(id || 0);

            document.querySelectorAll('.modo-comments__replying').forEach(function (existing) {
                if (existing.parentNode) {
                    existing.parentNode.removeChild(existing);
                }
            });

            if (id > 0) {
                replyNotice = document.createElement('div');
                replyNotice.className = 'modo-comments__replying modo-comments__replying--js';
                replyNotice.innerHTML = '<span></span> <a href="#respond"></a>';
                replyNotice.querySelector('span').textContent = (l10n.replyingTo || 'Replying to %s').replace('%s', name || '');
                var cancel = replyNotice.querySelector('a');
                cancel.textContent = l10n.cancel || 'Cancel';
                cancel.addEventListener('click', function (event) {
                    event.preventDefault();
                    setParent(0, '');
                });
                form.parentNode.insertBefore(replyNotice, form);
            }
        }

        document.querySelectorAll('[data-modo-reply-to]').forEach(function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                var id = parseInt(link.getAttribute('data-modo-reply-to') || '0', 10);
                var name = link.getAttribute('data-modo-reply-name') || '';
                setParent(id, name);
                if (textarea) {
                    textarea.focus();
                }
                var respond = document.getElementById('respond');
                if (respond) {
                    respond.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            });
        });

        document.querySelectorAll('[data-modo-cancel-reply]').forEach(function (link) {
            link.addEventListener('click', function (event) {
                event.preventDefault();
                setParent(0, '');
            });
        });

        document.querySelectorAll('[data-modo-confirm]').forEach(function (link) {
            link.addEventListener('click', function (event) {
                if (!window.confirm(link.getAttribute('data-modo-confirm') || 'Are you sure?')) {
                    event.preventDefault();
                }
            });
        });

        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) {
                return;
            }
            var button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
                button.dataset.originalText = button.textContent;
                button.textContent = l10n.sending || 'Sending...';
            }
        });

        if (textarea && maxLength > 0) {
            textarea.addEventListener('input', function () {
                if (textarea.value.length > maxLength) {
                    textarea.value = textarea.value.slice(0, maxLength);
                    updateCounter();
                }
            });
        }
    });
}());
