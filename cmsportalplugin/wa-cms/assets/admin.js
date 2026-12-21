(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    function filterOptions(input, select) {
        if (!input || !select) {
            return;
        }
        var term = input.value.toLowerCase().trim();
        Array.prototype.forEach.call(select.options, function (option) {
            if (option.getAttribute('data-keep') === '1') {
                return;
            }
            option.hidden = term !== '' && option.text.toLowerCase().indexOf(term) === -1;
        });
    }

    function wireFilters(root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-wa-filter]'), function (input) {
            var target = document.getElementById(input.getAttribute('data-wa-filter'));
            input.addEventListener('input', function () {
                filterOptions(input, target);
            });
        });
    }

    function wireCheckboxes(root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-wa-check-all]'), function (box) {
            var selector = box.getAttribute('data-wa-check-all');
            box.addEventListener('change', function () {
                Array.prototype.forEach.call(root.querySelectorAll(selector), function (item) {
                    item.checked = box.checked;
                });
            });
        });
    }

    function wireConfirm(root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-wa-confirm]'), function (element) {
            var eventName = element.tagName === 'FORM' ? 'submit' : 'click';
            element.addEventListener(eventName, function (event) {
                var message = element.getAttribute('data-wa-confirm') || (window.waCms && window.waCms.confirmDelete) || 'Are you sure?';
                if (!window.confirm(message)) {
                    event.preventDefault();
                }
            });
        });
    }

    function wireReorder(root) {
        var list = root.querySelector('[data-wa-media-list]');
        if (!list) {
            return;
        }
        Array.prototype.forEach.call(list.querySelectorAll('[data-wa-media-move]'), function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                var row = button.closest('[data-wa-media-row]');
                if (!row) {
                    return;
                }
                var sibling = button.getAttribute('data-wa-media-move') === 'up'
                    ? row.previousElementSibling
                    : row.nextElementSibling;
                if (!sibling || sibling.hasAttribute('data-wa-media-head')) {
                    return;
                }
                if (button.getAttribute('data-wa-media-move') === 'up') {
                    list.insertBefore(row, sibling);
                } else {
                    list.insertBefore(sibling, row);
                }
                renumber(list);
            });
        });
        Array.prototype.forEach.call(list.querySelectorAll('[data-wa-primary]'), function (radio) {
            radio.addEventListener('change', function () {
                var row = radio.closest('[data-wa-media-row]');
                if (!row || !radio.checked) {
                    return;
                }
                Array.prototype.forEach.call(list.querySelectorAll('[data-wa-media-row]'), function (item) {
                    Array.prototype.forEach.call(item.querySelectorAll('[data-wa-include]'), function (box) {
                        box.checked = item === row;
                    });
                });
            });
        });
    }

    function renumber(list) {
        var index = 0;
        Array.prototype.forEach.call(list.querySelectorAll('[data-wa-media-row]'), function (row) {
            var input = row.querySelector('[data-wa-order]');
            if (input) {
                index += 1;
                input.value = String(index);
            }
        });
    }

    function wireRules(root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-wa-add-rule]'), function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                var target = document.getElementById(button.getAttribute('data-wa-add-rule'));
                if (!target) {
                    return;
                }
                var template = target.querySelector('[data-wa-rule-template]');
                if (!template) {
                    return;
                }
                var clone = template.cloneNode(true);
                clone.removeAttribute('data-wa-rule-template');
                clone.style.display = '';
                target.insertBefore(clone, target.querySelector('[data-wa-rule-actions]'));
            });
        });
        Array.prototype.forEach.call(root.querySelectorAll('[data-wa-remove-rule]'), function (button) {
            button.addEventListener('click', function (event) {
                event.preventDefault();
                var row = button.closest('[data-wa-rule-row]');
                if (row) {
                    row.parentNode.removeChild(row);
                }
            });
        });
    }

    ready(function () {
        var root = document.querySelector('.wa-cms-wrap') || document;
        wireFilters(root);
        wireCheckboxes(root);
        wireConfirm(root);
        wireReorder(root);
        wireRules(root);
    });
}());
