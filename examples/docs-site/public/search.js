// docs-site search: looks through every page's title, headings and text, in the browser. The index is a script
// (search-index.js, which sets window.raphpSearchIndex), loaded the first time you use the box, so the same code works
// served and from an exported folder on the disk.
(function () {
    'use strict';
    const root = document.body.dataset.root || '';
    const input = document.getElementById('search');
    const list = document.getElementById('results');
    if (!input || !list) return;
    let loading = null;

    function load() {
        if (!loading) {
            loading = new Promise(function (resolve, reject) {
                const script = document.createElement('script');
                script.src = root + 'search-index.js';
                script.onload = function () { resolve(window.raphpSearchIndex || []); };
                script.onerror = function () { reject(new Error('the search index could not be loaded')); };
                document.head.appendChild(script);
            });
        }
        return loading;
    }

    function escape(text) {
        return text.replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; });
    }

    function snippet(text, words) {
        const lower = text.toLowerCase();
        let at = -1;
        for (const w of words) { at = lower.indexOf(w); if (at >= 0) break; }
        if (at < 0) return '';
        const start = Math.max(0, at - 60);
        let out = escape((start > 0 ? '… ' : '') + text.slice(start, at + 120) + ' …');
        for (const w of words) {
            out = out.replace(new RegExp('(' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'gi'), '<mark>$1</mark>');
        }
        return out;
    }

    function search(index, query) {
        const words = query.toLowerCase().split(/\s+/).filter(function (w) { return w.length > 1; });
        if (words.length === 0) return [];
        const hits = [];
        for (const page of index) {
            const title = page.title.toLowerCase();
            const text = page.text.toLowerCase();
            let score = 0;
            let all = true;
            for (const w of words) {
                const inTitle = title.includes(w);
                const inText = text.includes(w);
                if (!inTitle && !inText) { all = false; break; }
                score += (inTitle ? 10 : 0) + Math.min(5, text.split(w).length - 1);
            }
            if (!all) continue;
            hits.push({ url: page.url, title: page.title, where: page.section, score: score, snippet: snippet(page.text, words) });
            for (const [heading, url] of page.headings) {
                const h = heading.toLowerCase();
                if (words.every(function (w) { return h.includes(w); })) {
                    hits.push({ url: url, title: heading, where: page.section + ' › ' + page.title, score: score + 20, snippet: '' });
                }
            }
        }
        hits.sort(function (a, b) { return b.score - a.score; });
        return hits.slice(0, 20);
    }

    function show(hits, query) {
        list.hidden = query.trim() === '';
        if (list.hidden) return;
        if (hits.length === 0) { list.innerHTML = '<li class="none">Nothing found</li>'; return; }
        list.innerHTML = hits.map(function (h) {
            return '<li><a href="' + escape(root + h.url) + '">' + escape(h.title)
                + '<span class="where">' + escape(h.where) + '</span>'
                + (h.snippet ? '<span class="snippet">' + h.snippet + '</span>' : '') + '</a></li>';
        }).join('');
    }

    input.addEventListener('focus', function () { load().catch(function () {}); });
    input.addEventListener('input', function () {
        const query = input.value;
        load().then(function (index) { if (input.value === query) show(search(index, query), query); })
            .catch(function (error) { list.hidden = false; list.innerHTML = '<li class="none">' + escape(error.message) + '</li>'; });
    });
    input.form.addEventListener('submit', function (event) {
        event.preventDefault();
        const first = list.querySelector('a');
        if (first) window.location.href = first.href;
    });
    input.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { input.value = ''; list.hidden = true; }
        if (event.key === 'ArrowDown') { const first = list.querySelector('a'); if (first) { event.preventDefault(); first.focus(); } }
    });
    list.addEventListener('keydown', function (event) {
        const items = Array.from(list.querySelectorAll('a'));
        const at = items.indexOf(document.activeElement);
        if (event.key === 'ArrowDown' && at < items.length - 1) { event.preventDefault(); items[at + 1].focus(); }
        if (event.key === 'ArrowUp') { event.preventDefault(); (at > 0 ? items[at - 1] : input).focus(); }
        if (event.key === 'Escape') { list.hidden = true; input.focus(); }
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === '/' && document.activeElement !== input) { event.preventDefault(); input.focus(); }
    });
    document.addEventListener('click', function (event) { if (!input.form.contains(event.target)) list.hidden = true; });
})();
