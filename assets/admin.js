(function () {
    'use strict';

    // Підтвердження небезпечних дій.
    document.addEventListener('click', function (event) {
        var el = event.target.closest('[data-ucu-confirm]');
        if (el && !window.confirm(el.getAttribute('data-ucu-confirm'))) {
            event.preventDefault();
        }
    });

    // Слоти: вибір галочками — усі / цілий день / лічильник.
    var bulkForm = document.getElementById('ucu-slots-bulk');
    if (bulkForm) {
        var boxes = function () { return bulkForm.querySelectorAll('input[name="slot_ids[]"]'); };
        var counter = bulkForm.querySelector('[data-ucu-selected-count]');
        var updateCount = function () {
            var n = 0;
            boxes().forEach(function (box) { if (box.checked) { n++; } });
            if (counter) { counter.textContent = n; }
        };
        bulkForm.addEventListener('change', function (event) {
            var target = event.target;
            if (target.hasAttribute('data-ucu-check-all')) {
                boxes().forEach(function (box) { box.checked = target.checked; });
                bulkForm.querySelectorAll('[data-ucu-check-day]').forEach(function (box) { box.checked = target.checked; });
            } else if (target.hasAttribute('data-ucu-check-day')) {
                var day = target.getAttribute('data-ucu-check-day');
                bulkForm.querySelectorAll('input[data-ucu-day="' + day + '"]').forEach(function (box) { box.checked = target.checked; });
            }
            updateCount();
        });

        // Shift+клік — вибрати діапазон.
        var last = null;
        bulkForm.addEventListener('click', function (event) {
            var box = event.target;
            if (box.name !== 'slot_ids[]') { return; }
            var list = Array.prototype.slice.call(boxes());
            if (event.shiftKey && last) {
                var a = list.indexOf(last), b = list.indexOf(box);
                list.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (item) { item.checked = box.checked; });
                updateCount();
            }
            last = box;
        });

        var actionSelect = bulkForm.querySelector('[data-ucu-bulk-action]');
        var assignFields = bulkForm.querySelector('[data-ucu-assign-fields]');
        var toggleAssign = function () {
            if (assignFields) { assignFields.style.display = actionSelect.value === 'assign' ? '' : 'none'; }
        };
        if (actionSelect) {
            actionSelect.addEventListener('change', toggleAssign);
            toggleAssign();
        }
        bulkForm.addEventListener('submit', function (event) {
            var selected = 0;
            boxes().forEach(function (box) { if (box.checked) { selected++; } });
            if (!selected) {
                event.preventDefault();
                window.alert('Позначте галочками хоча б один слот.');
                return;
            }
            if (actionSelect && actionSelect.value === 'delete') {
                var booked = 0;
                boxes().forEach(function (box) { if (box.checked) { booked += parseInt(box.getAttribute('data-ucu-booked') || '0', 10); } });
                var text = 'Видалити вибрані слоти (' + selected + ')?';
                if (booked) {
                    text = 'На вибраних слотах записано студентів: ' + booked + '. Їхні заявки буде СКАСОВАНО, події видалено з календаря, учасники отримають скасування.\n\nВидалити слоти (' + selected + ')?';
                }
                if (!window.confirm(text)) { event.preventDefault(); }
            }
        });
        updateCount();
    }

    // Налаштування: показувати лише поля обраного способу доступу.
    var modeRadios = document.querySelectorAll('input[name$="[auth_mode]"]');
    if (modeRadios.length) {
        var applyMode = function () {
            var mode = '';
            modeRadios.forEach(function (radio) { if (radio.checked) { mode = radio.value; } });
            document.querySelectorAll('.ucu-mode').forEach(function (row) {
                row.style.display = row.classList.contains('ucu-mode--' + mode) ? '' : 'none';
            });
        };
        modeRadios.forEach(function (radio) { radio.addEventListener('change', applyMode); });
        applyMode();
    }

    // Команда: підказки користувачів сайту за email / імʼям.
    var search = document.querySelector('[data-ucu-user-search]');
    if (search && window.ucuCollegiumAdmin) {
        var list = document.getElementById(search.getAttribute('list'));
        var timer = null;
        search.addEventListener('input', function () {
            clearTimeout(timer);
            var term = search.value.trim();
            if (term.length < 2) { return; }
            timer = setTimeout(function () {
                var url = window.ucuCollegiumAdmin.ajaxUrl + '?action=ucu_collegium_user_search&nonce=' + encodeURIComponent(window.ucuCollegiumAdmin.nonce) + '&term=' + encodeURIComponent(term);
                fetch(url, { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (res) {
                        if (!res || !res.success || !list) { return; }
                        list.innerHTML = '';
                        res.data.users.forEach(function (user) {
                            var option = document.createElement('option');
                            option.value = user.email;
                            option.label = user.label;
                            list.appendChild(option);
                        });
                    })
                    .catch(function () {});
            }, 250);
        });
    }
})();
