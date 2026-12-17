/**
 * ダッシュボードの「あなたへの承認待ち」ウィジェット（5o-2。00 §3.2.3・§5.3）。
 * summary API の approver_widgets.pending_list を読んで一覧を入れる。ページの表示は止めない（読み込み中は仮の行）。
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var box = document.getElementById('ap-pending-widget');
        if (!box || typeof window.imsPortal === 'undefined') {
            return;
        }
        var list  = box.querySelector('[data-role="list"]');
        var count = box.querySelector('[data-role="count"]');
        var empty = box.querySelector('[data-role="empty"]');
        var more  = box.querySelector('[data-role="more"]');
        var error = box.querySelector('[data-role="error"]');

        function done() {
            box.setAttribute('aria-busy', 'false');
        }

        function el(tag, cls, text) {
            var e = document.createElement(tag);
            if (cls) { e.className = cls; }
            if (text) { e.textContent = text; }
            return e;
        }

        fetch(window.imsPortal.restUrl + 'portal/summary', {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': window.imsPortal.nonce }
        }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
        }).then(function (data) {
            var pl = data && data.approver_widgets && data.approver_widgets.pending_list;
            if (!pl || !Array.isArray(pl.items)) { throw new Error('no pending_list'); }
            list.innerHTML = '';
            pl.items.forEach(function (it) {
                var li = el('li', 'ap-widget-row');
                var a  = el('a', 'ap-widget-link');
                a.href = it.url;
                a.appendChild(el('span', 'ap-widget-who', it.applicant));
                a.appendChild(el('span', 'ap-widget-type', it.type_name));
                a.appendChild(el('span', 'ap-widget-step', it.step));
                a.appendChild(el('span', 'ap-widget-date', it.submitted ? it.submitted + ' 提出' : ''));
                li.appendChild(a);
                list.appendChild(li);
            });
            if (pl.total > 0) {
                count.textContent = pl.total + '件';
                count.hidden = false;
            } else {
                empty.hidden = false;
            }
            if (pl.more > 0) {
                more.textContent = 'ほか ' + pl.more + ' 件あります。「承認待ちの一覧へ」から確認してください。';
                more.hidden = false;
            }
            done();
        }).catch(function () {
            list.innerHTML = '';
            error.hidden = false;
            done();
        });
    });
})();
