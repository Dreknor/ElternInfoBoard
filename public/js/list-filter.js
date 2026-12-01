/*
 * Filter für „Alle Nachrichten“ und „Alle Termine“ (resources/views/components/list-filter.blade.php).
 *
 * Einträge tragen data-filter-* Attribute (App\Support\ListFilter). Kombination:
 *   - innerhalb einer Kategorie (Für wen / Art) gilt ODER,
 *   - zwischen Kategorien und Zeitraum gilt UND.
 * Aktive Filter erscheinen als entfernbare Etiketten neben dem Knopf „Filter“.
 * Ein Kind steht für alle Gruppen, aus denen sich die Mitgliedschaft der Eltern ableitet.
 * Die Auswahl wird je Nutzer und Seite im Browser gemerkt.
 */
(function () {
    'use strict';

    function pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function isoDate(d) {
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }

    function periodRange(period) {
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        var start, end;

        if (period === 'this-week' || period === 'next-week') {
            var weekday = (today.getDay() + 6) % 7; // Montag = 0
            start = new Date(today);
            start.setDate(today.getDate() - weekday + (period === 'next-week' ? 7 : 0));
            end = new Date(start);
            end.setDate(start.getDate() + 6);
        } else if (period === 'this-month' || period === 'next-month') {
            var offset = period === 'next-month' ? 1 : 0;
            start = new Date(today.getFullYear(), today.getMonth() + offset, 1);
            end = new Date(today.getFullYear(), today.getMonth() + offset + 1, 0);
        } else {
            return null;
        }

        return { start: isoDate(start), end: isoDate(end) };
    }

    function splitIds(value) {
        return (value || '').split(/\s+/).filter(Boolean);
    }

    function storageGet(key) {
        try {
            return JSON.parse(window.localStorage.getItem(key) || 'null');
        } catch (e) {
            return null;
        }
    }

    function storageSet(key, value) {
        try {
            window.localStorage.setItem(key, JSON.stringify(value));
        } catch (e) {
            // Speicher nicht verfügbar (privater Modus o. Ä.) – Filter funktioniert trotzdem.
        }
    }

    function init(root) {
        var scope = root.getAttribute('data-scope');
        var target = document.querySelector(root.getAttribute('data-target'));
        if (!target) {
            return;
        }

        var storageKey = 'eib.listFilter.' + scope + '.' + (root.getAttribute('data-user') || '0');
        var singular = root.getAttribute('data-singular');
        var plural = root.getAttribute('data-plural');

        var chips = Array.prototype.slice.call(root.querySelectorAll('[data-filter-chip]'));
        var status = root.querySelector('[data-filter-status]');
        var resetButton = root.querySelector('[data-filter-reset]');
        var badge = root.querySelector('[data-filter-badge]');
        var activeList = root.querySelector('[data-filter-active]');
        var toggle = root.querySelector('[data-filter-toggle]');
        var panel = root.querySelector('[data-filter-panel]');
        var empty = document.querySelector('[data-filter-empty="' + scope + '"]');
        var externalReset = document.querySelector('[data-filter-reset-external="' + scope + '"]');
        var groupsMore = root.querySelector('[data-filter-groups-more]');
        var groupsList = root.querySelector('[data-filter-groups-list]');

        var items = Array.prototype.slice.call(target.querySelectorAll('[data-filter-item]')).map(function (el) {
            return {
                el: el,
                groups: splitIds(el.getAttribute('data-filter-groups')),
                personal: el.getAttribute('data-filter-personal') === '1',
                kinds: splitIds(el.getAttribute('data-filter-kinds')),
                start: el.getAttribute('data-filter-start'),
                end: el.getAttribute('data-filter-end'),
                countable: el.hasAttribute('data-filter-countable')
            };
        });
        var sections = Array.prototype.slice.call(target.querySelectorAll('[data-filter-section]'));
        var total = items.filter(function (i) { return i.countable; }).length;

        var state = { who: [], kinds: [], period: '' };

        function chipFor(type, value) {
            for (var i = 0; i < chips.length; i++) {
                if (chips[i].getAttribute('data-filter-chip') === type && chips[i].getAttribute('data-value') === value) {
                    return chips[i];
                }
            }
            return null;
        }

        function whoChip(value) {
            return chipFor(value.charAt(0) === 'c' ? 'child' : (value === 'personal' ? 'personal' : 'group'), value);
        }

        function matches(item, s) {
            if (s.who.length) {
                var hit = false;
                for (var w = 0; w < s.who.length && !hit; w++) {
                    if (s.who[w] === 'personal') {
                        hit = item.personal;
                        continue;
                    }
                    var chip = whoChip(s.who[w]);
                    var groups = chip ? splitIds(chip.getAttribute('data-groups')) : [];
                    for (var g = 0; g < groups.length && !hit; g++) {
                        hit = item.groups.indexOf(groups[g]) !== -1;
                    }
                }
                if (!hit) {
                    return false;
                }
            }

            if (s.kinds.length) {
                var kindHit = false;
                for (var k = 0; k < s.kinds.length && !kindHit; k++) {
                    kindHit = item.kinds.indexOf(s.kinds[k]) !== -1;
                }
                if (!kindHit) {
                    return false;
                }
            }

            if (s.period && item.start) {
                var range = periodRange(s.period);
                if (range && (item.start > range.end || (item.end || item.start) < range.start)) {
                    return false;
                }
            }

            return true;
        }

        function countWith(overrides) {
            var s = {
                who: overrides.who || state.who,
                kinds: overrides.kinds || state.kinds,
                period: overrides.hasOwnProperty('period') ? overrides.period : state.period
            };
            var n = 0;
            for (var i = 0; i < items.length; i++) {
                if (items[i].countable && matches(items[i], s)) {
                    n++;
                }
            }
            return n;
        }

        function activeCount() {
            return state.who.length + state.kinds.length + (state.period ? 1 : 0);
        }

        function renderActive() {
            if (!activeList) {
                return;
            }
            activeList.textContent = '';
            var entries = state.who.map(function (v) { return whoChip(v); })
                .concat(state.kinds.map(function (v) { return chipFor('kind', v); }))
                .concat(state.period ? [chipFor('period', state.period)] : []);

            entries.forEach(function (chip) {
                if (!chip) {
                    return;
                }
                var label = chip.getAttribute('data-label') || '';
                var pill = document.createElement('button');
                pill.type = 'button';
                pill.className = 'list-filter-pill';
                pill.setAttribute('aria-label', 'Filter „' + label + '“ entfernen');
                pill.appendChild(document.createTextNode(label));
                var icon = document.createElement('i');
                icon.className = 'fas fa-times';
                icon.setAttribute('aria-hidden', 'true');
                pill.appendChild(icon);
                pill.addEventListener('click', function () {
                    remove(chip);
                });
                activeList.appendChild(pill);
            });
        }

        function remove(chip) {
            var type = chip.getAttribute('data-filter-chip');
            var value = chip.getAttribute('data-value');
            if (type === 'period') {
                state.period = '';
            } else {
                var list = type === 'kind' ? state.kinds : state.who;
                var idx = list.indexOf(value);
                if (idx !== -1) {
                    list.splice(idx, 1);
                }
            }
            apply();
        }

        function apply() {
            var visible = 0;
            items.forEach(function (item) {
                var ok = matches(item, state);
                item.el.classList.toggle('is-filtered-out', !ok);
                if (ok && item.countable) {
                    visible++;
                }
            });

            sections.forEach(function (section) {
                var any = section.querySelector('[data-filter-item]:not(.is-filtered-out)');
                section.classList.toggle('is-filtered-out', !any);
            });

            // Chips: Anzahl, wenn nur dieser Wert in seiner Kategorie gewählt wäre
            chips.forEach(function (chip) {
                var type = chip.getAttribute('data-filter-chip');
                var value = chip.getAttribute('data-value');
                var pressed = type === 'period'
                    ? state.period === value
                    : (type === 'kind' ? state.kinds : state.who).indexOf(value) !== -1;
                chip.setAttribute('aria-pressed', pressed ? 'true' : 'false');

                var counter = chip.querySelector('[data-filter-count]');
                if (!counter) {
                    return;
                }
                var n = type === 'kind' ? countWith({ kinds: [value] }) : countWith({ who: [value] });
                counter.textContent = String(n);
                chip.classList.toggle('is-empty', n === 0);
            });

            var active = activeCount();
            renderActive();
            if (status) {
                status.textContent = active
                    ? visible + ' von ' + total + ' ' + (total === 1 ? singular : plural) + ' angezeigt'
                    : total + ' ' + (total === 1 ? singular : plural);
            }
            if (resetButton) {
                resetButton.classList.toggle('hidden', !active);
            }
            if (badge) {
                badge.textContent = String(active);
                badge.classList.toggle('hidden', !active);
            }
            if (empty) {
                empty.classList.toggle('hidden', !(total > 0 && visible === 0));
            }

            storageSet(storageKey, { who: state.who, kinds: state.kinds, period: state.period });
        }

        function toggleValue(list, value) {
            var idx = list.indexOf(value);
            if (idx === -1) {
                list.push(value);
            } else {
                list.splice(idx, 1);
            }
        }

        function reset() {
            state = { who: [], kinds: [], period: '' };
            apply();
        }

        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                var type = chip.getAttribute('data-filter-chip');
                var value = chip.getAttribute('data-value');
                if (type === 'period') {
                    state.period = value;
                } else if (type === 'kind') {
                    toggleValue(state.kinds, value);
                } else {
                    toggleValue(state.who, value);
                }
                apply();
            });
        });

        if (resetButton) {
            resetButton.addEventListener('click', reset);
        }
        if (externalReset) {
            externalReset.addEventListener('click', reset);
        }

        if (toggle && panel) {
            toggle.addEventListener('click', function () {
                var open = panel.classList.toggle('hidden') === false;
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }

        if (groupsMore && groupsList) {
            groupsMore.addEventListener('click', function () {
                groupsList.classList.remove('list-filter-groups--collapsed');
                groupsMore.remove();
            });
        }

        // Gemerkte Auswahl wiederherstellen (nur Werte, die es noch gibt)
        var saved = storageGet(storageKey);
        if (saved) {
            state.who = (saved.who || []).filter(function (v) { return !!whoChip(v); });
            state.kinds = (saved.kinds || []).filter(function (v) { return !!chipFor('kind', v); });
            state.period = saved.period && chipFor('period', saved.period) ? saved.period : '';
        }

        apply();
    }

    function boot() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-list-filter]'), init);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
