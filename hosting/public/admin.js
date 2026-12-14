// Orion Hosting, the owner's page (Admin -> Hosting): shows one section at a time, and in
// Settings one part at a time. The side menu (and the address after "#") picks what is shown.
// Without this file every section is simply shown one below the other, so nothing is lost.
(function () {
    'use strict';
    var sections = Array.prototype.slice.call(document.querySelectorAll('section.sec'));
    var links = Array.prototype.slice.call(document.querySelectorAll('.side a[href^="#"]'));
    if (!sections.length) return;
    document.body.classList.add('tabs');

    // Settings: a menu of its parts, inside the form (all parts stay in the form, so one Save
    // button still saves everything; a part that is not shown keeps what was typed in it)
    var groups = Array.prototype.slice.call(document.querySelectorAll('#settings .sgroup'));
    var tabs = [];
    if (groups.length) {
        var bar = document.createElement('nav');
        bar.className = 'tabsbar';
        groups.forEach(function (g) {
            var a = document.createElement('a');
            a.href = '#' + g.id;
            a.textContent = g.getAttribute('data-title') || g.id;
            bar.appendChild(a);
            tabs.push(a);
        });
        var form = groups[0].parentNode;
        form.insertBefore(bar, form.firstChild);
    }
    function showGroup(g) {
        groups.forEach(function (x) { x.hidden = x !== g; });
        tabs.forEach(function (a) { a.classList.toggle('on', a.getAttribute('href') === '#' + g.id); });
    }

    function show(hash, jump) {
        var id = (hash || '').replace(/^#/, '');
        var target = id ? document.getElementById(id) : null;
        var sec = target ? target.closest('section.sec') : null;
        if (!sec) sec = sections[0];
        sections.forEach(function (s) { s.hidden = s !== sec; });
        links.forEach(function (a) { a.classList.toggle('on', a.getAttribute('href') === '#' + sec.id); });
        var on = document.querySelector('.side a.on');
        if (on && on.parentNode.scrollWidth > on.parentNode.clientWidth) on.parentNode.scrollLeft = on.offsetLeft - 14;      // phone: the menu is a row
        if (groups.length && sec.id === 'settings') {
            var g = target ? target.closest('.sgroup') : null;
            showGroup(g || groups.filter(function (x) { return !x.hidden; })[0] || groups[0]);
        }
        if (jump) window.scrollTo(0, 0);
    }
    if (groups.length) showGroup(groups[0]);

    window.addEventListener('hashchange', function () { show(location.hash, true); });
    show(location.hash, !!location.hash);
})();
