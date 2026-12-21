/**
 * IMS Hirosaki ポータル共通JS（Phase 0 最小実装）
 *
 * imsPortal グローバル変数（restUrl, nonce）は Assets::enqueue_portal_assets() から
 * wp_localize_script で渡される。各モジュールのJSはこれを使って ims/v1 を叩く。
 *
 * 例：
 *   fetch(imsPortal.restUrl + 'portal/summary', {
 *       headers: { 'X-WP-Nonce': imsPortal.nonce }
 *   }).then(res => res.json());
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        setupLauncherSchemeLaunch();

        if (typeof window.imsPortal === 'undefined') {
            return;
        }
        setupBell();
    });

    /**
     * ヘッダーの🔔（00 §3.3。5p）。ページを開いたときに1回だけ件数を読む（ポーリングはしない）。
     * 0件なら数字は出さない。押すと、対応が必要な画面（差し戻し・承認待ち → 申請・承認、打刻漏れ → 打刻）を開く。
     */
    function setupBell() {
        var bell = document.querySelector('[data-ims-bell]');
        if (!bell) { return; }
        var countEl = bell.querySelector('.ims-bell__count');
        var target = null;

        bell.addEventListener('click', function () {
            if (target) { window.location.href = target; }
        });

        fetch(window.imsPortal.restUrl + 'portal/badge-count', {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': window.imsPortal.nonce }
        }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
        }).then(function (data) {
            var n = parseInt(data && data.count, 10) || 0;
            target = n > 0 && data.target ? data.target : null;
            if (n > 0) {
                countEl.textContent = n > 99 ? '99+' : String(n);
                countEl.hidden = false;
                bell.setAttribute('aria-label', '通知（対応が必要なもの ' + n + ' 件）');
            }
        }).catch(function () {
            // 読めなくてもページの操作は止めない（数字を出さないだけ）
        });
    }

    /**
     * 外部ツールランチャー：protocol_scheme があるツールは、クリック時に
     * デスクトップアプリ起動を優先し、失敗時は data-href（Web URL）を別タブで開く。
     * ブラウザ仕様上、起動可否の確実な検知はできないため、短いタイムアウトで
     * フォールバックする一般的な方式を用いる。
     */
    function setupLauncherSchemeLaunch() {
        var items = document.querySelectorAll('.ims-launcher-item[data-scheme]');
        items.forEach(function (link) {
            link.addEventListener('click', function (e) {
                var scheme = link.getAttribute('data-scheme');
                var webUrl = link.getAttribute('href');
                if (!scheme) { return; }
                // 念のための二重の守り：スクリプトが動く形式は起動しない（判定の正本はサーバー側 LauncherSchemeRule。A9）
                if (/^\s*(javascript|vbscript|livescript|data|blob|file):/i.test(scheme)) { return; }
                e.preventDefault();

                // アプリ起動を試みる（隠しiframe）
                var iframe = document.createElement('iframe');
                iframe.style.display = 'none';
                iframe.src = scheme;
                document.body.appendChild(iframe);

                // 一定時間後、Web URL を別タブで開く（アプリが前面化すれば
                // ページはブラー状態になり、このタイマは実質無視されやすい）
                var fallback = window.setTimeout(function () {
                    window.open(webUrl, '_blank', 'noopener,noreferrer');
                }, 1200);
                window.addEventListener('blur', function () {
                    window.clearTimeout(fallback);
                }, { once: true });

                window.setTimeout(function () {
                    if (iframe.parentNode) { iframe.parentNode.removeChild(iframe); }
                }, 2000);
            });
        });
    }
})();
