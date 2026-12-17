/**
 * 稟議の設定画面（05 §5.5）の JS。
 * 申請の種類の行をドラッグで並べ替える（HTML5 Drag and Drop）。行の中の order[] が並び順になるので、
 * 並べ替えたら「申請の種類を保存」で保存する。キーボードでも動かせるよう、つまみにフォーカスして ↑↓ で移動できる。
 *
 * 通知の設定（5i）：「テスト送信」は別フォームに、その行の入力中の URL（空なら保存済みを使う）と種類を写して送る。
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var testForm = document.getElementById('ims-ap-test-form');
        if (testForm) {
            document.querySelectorAll('.ims-ap-test').forEach(function (button) {
                button.addEventListener('click', function () {
                    var input = document.getElementById(button.dataset.input);
                    testForm.querySelector('[name="test_url"]').value = input ? input.value.trim() : '';
                    testForm.querySelector('[name="test_type"]').value = button.dataset.type || '0';
                    button.disabled = true;
                    testForm.submit();
                });
            });
        }

        var body = document.querySelector('.ims-ap-sortable');
        if (!body) { return; }
        var dragging = null;

        body.querySelectorAll('.ims-ap-handle').forEach(function (h) {
            h.setAttribute('tabindex', '0');
            h.setAttribute('role', 'button');
            h.setAttribute('aria-label', '並べ替え（↑↓キーで移動）');
            h.removeAttribute('aria-hidden');
        });

        // つまみを押したときだけ行をドラッグできるようにする（名前の入力欄の文字選択を邪魔しない）
        body.addEventListener('mousedown', function (e) {
            var h = e.target.closest('.ims-ap-handle');
            if (h) { h.closest('tr').setAttribute('draggable', 'true'); }
        });
        body.addEventListener('mouseup', function (e) {
            var row = e.target.closest('tr');
            if (row && row !== dragging) { row.removeAttribute('draggable'); }
        });

        body.addEventListener('dragstart', function (e) {
            var row = e.target.closest('tr');
            if (!row || row.getAttribute('draggable') !== 'true') { e.preventDefault(); return; }
            dragging = row;
            row.classList.add('is-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', '');
        });
        body.addEventListener('dragover', function (e) {
            if (!dragging) { return; }
            e.preventDefault();
            var row = e.target.closest('tr');
            if (!row || row === dragging) { return; }
            var rect = row.getBoundingClientRect();
            body.insertBefore(dragging, (e.clientY - rect.top) > rect.height / 2 ? row.nextSibling : row);
        });
        body.addEventListener('dragend', function () {
            if (dragging) { dragging.classList.remove('is-dragging'); dragging.removeAttribute('draggable'); }
            dragging = null;
        });
        body.addEventListener('keydown', function (e) {
            if (!e.target.classList.contains('ims-ap-handle')) { return; }
            var row = e.target.closest('tr');
            if (e.key === 'ArrowUp' && row.previousElementSibling) {
                e.preventDefault(); body.insertBefore(row, row.previousElementSibling); e.target.focus();
            } else if (e.key === 'ArrowDown' && row.nextElementSibling) {
                e.preventDefault(); body.insertBefore(row.nextElementSibling, row); e.target.focus();
            }
        });
    });
})();
