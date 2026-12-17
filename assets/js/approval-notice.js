/**
 * ダッシュボードの「通勤交通費を0円に変更しました」のお知らせ（5o-3）。「確認しました」で消す。
 */
(function () {
    'use strict';

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.ap-zero-notice [data-dismiss]') : null;
        if (!btn || typeof window.imsPortal === 'undefined') {
            return;
        }
        var box = btn.closest('.ap-zero-notice');
        var id  = box.getAttribute('data-approval-id');
        btn.disabled = true;
        fetch(window.imsPortal.restUrl + 'approval/notices/' + encodeURIComponent(id) + '/dismiss', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': window.imsPortal.nonce }
        }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            box.parentNode.removeChild(box);
        }).catch(function () {
            btn.disabled = false;
            btn.textContent = 'もう一度押してください';
        });
    });
})();
