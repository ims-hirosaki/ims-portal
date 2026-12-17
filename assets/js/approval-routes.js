/**
 * 承認ルート設定画面（05 §5.4）の JS。
 * ・「＋ ステップを追加」：雛形（#ims-ap-step-template）からステップを足す
 * ・「削除」：ステップを取り除く
 * ・承認者の種類が「特定の人を指名」のときだけ、人の選択を出す
 * ステップ番号は並び順で振り直す（保存時もサーバー側で 1 から振り直す）。
 */
(function () {
    'use strict';

    function renumber(card) {
        var steps = card.querySelectorAll('.ims-ap-step');
        steps.forEach(function (step, i) {
            var num = step.querySelector('.ims-ap-step-num');
            if (num) { num.textContent = String(i + 1); }
        });
        var empty = card.querySelector('.ims-ap-empty');
        if (empty) { empty.hidden = steps.length > 0; }
        var list = card.querySelector('.ims-ap-steps');
        var add = card.querySelector('.ims-ap-add');
        if (list && add) { add.disabled = steps.length >= parseInt(list.getAttribute('data-max') || '10', 10); }
    }

    function syncType(step) {
        var type = step.querySelector('.ims-ap-type');
        var user = step.querySelector('.ims-ap-user');
        var auto = step.querySelector('.ims-ap-auto');
        if (!type || !user) { return; }
        var specific = type.value === 'specific_user';
        user.hidden = !specific;
        if (auto) { auto.hidden = specific; }
    }

    document.addEventListener('DOMContentLoaded', function () {
        var tpl = document.getElementById('ims-ap-step-template');
        document.querySelectorAll('.ims-ap-card').forEach(function (card) {
            renumber(card);
            card.querySelectorAll('.ims-ap-step').forEach(syncType);
        });

        document.addEventListener('click', function (e) {
            var add = e.target.closest('.ims-ap-add');
            if (add && tpl) {
                var card = add.closest('.ims-ap-card');
                var list = card.querySelector('.ims-ap-steps');
                list.appendChild(tpl.content.firstElementChild.cloneNode(true));
                syncType(list.lastElementChild);
                renumber(card);
                return;
            }
            var remove = e.target.closest('.ims-ap-remove');
            if (remove) {
                var c = remove.closest('.ims-ap-card');
                remove.closest('.ims-ap-step').remove();
                renumber(c);
            }
        });

        document.addEventListener('change', function (e) {
            if (e.target.classList && e.target.classList.contains('ims-ap-type')) {
                syncType(e.target.closest('.ims-ap-step'));
            }
        });
    });
})();
