/**
 * 社員管理＞打刻ログ照会（02_time_tracking.md §4.2）のJS。
 *
 * ・行クリック相当の「履歴」ボタンで修正履歴行の表示/非表示を切り替える
 *   （履歴自体はPHPが最初から描画済み。ここではhidden属性の切り替えのみ）。
 * ・「修正」ボタンで打刻修正モーダルを開く。既存の打刻修正REST
 *   （POST ims/v1/timecard/logs/{log_id}/correct・2eで追加）をそのまま使う。
 *   権限（hr_admin/administratorは常に直接修正可）はサーバー側
 *   （PunchService::correct_punch）が判定する。
 * ・「取消」ボタンで打刻取り消しモーダルを開く。既存の打刻取り消しREST
 *   （POST ims/v1/timecard/logs/{log_id}/void・2iで追加）をそのまま使う。
 * ・「打刻を追加する」で、社員を選んで打刻を追加するモーダルを開く（修正管理表 A24。
 *   POST ims/v1/timecard/admin/logs/add。人事管理担当者以上だけ。判定はサーバー側）。
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var addBtn = document.querySelector('.ims-tc-add-btn');
        if (addBtn) {
            addBtn.addEventListener('click', openAddModal);
        }
        var table = document.querySelector('.ims-tc-log-table');
        if (!table) {
            return;
        }
        setupHistoryToggles(table);
        setupCorrectionButtons(table);
        setupVoidButtons(table);
    });

    function setupHistoryToggles(table) {
        Array.prototype.slice.call(table.querySelectorAll('.ims-tc-history-toggle')).forEach(function (btn) {
            btn.addEventListener('click', function () {
                var logId = btn.getAttribute('data-log-id');
                var row = table.querySelector('.ims-tc-history-row[data-log-id="' + logId + '"]');
                if (row) {
                    row.hidden = !row.hidden;
                }
            });
        });
    }

    function setupCorrectionButtons(table) {
        Array.prototype.slice.call(table.querySelectorAll('.ims-tc-correct-btn')).forEach(function (btn) {
            btn.addEventListener('click', function () {
                openCorrectionModal({
                    logId: btn.getAttribute('data-log-id'),
                    punchType: btn.getAttribute('data-punch-type'),
                    punchedAt: btn.getAttribute('data-punched-at'),
                    employee: btn.getAttribute('data-employee'),
                    workDate: btn.getAttribute('data-work-date')
                });
            });
        });
    }

    function setupVoidButtons(table) {
        Array.prototype.slice.call(table.querySelectorAll('.ims-tc-void-btn')).forEach(function (btn) {
            btn.addEventListener('click', function () {
                openVoidModal({
                    logId: btn.getAttribute('data-log-id'),
                    punchType: btn.getAttribute('data-punch-type'),
                    punchedAt: btn.getAttribute('data-punched-at'),
                    employee: btn.getAttribute('data-employee'),
                    workDate: btn.getAttribute('data-work-date')
                });
            });
        });
    }

    function restPost(path, body) {
        return withSubmittedConfirm(function (b) { return restPostOnce(path, b); }, body);
    }

    /**
     * 提出済みの月を人事・管理者が直すとき、サーバーは確認を求めて 409 'submitted_needs_confirmation' を返す（修正管理表 A5）。
     * 確認ダイアログで OK なら confirm_submitted を付けて送り直す。やめたら status 0 で返す。
     */
    function withSubmittedConfirm(send, body) {
        return send(body).then(function (res) {
            var data = res.data || {};
            if (data.code !== 'submitted_needs_confirmation') {
                return res;
            }
            if (!window.confirm(data.message || 'この月の勤怠は提出済みです。このまま続けますか？')) {
                return { status: 0, data: { ok: false, code: 'cancelled', message: '変更をやめました。' } };
            }
            var again = {};
            Object.keys(body || {}).forEach(function (k) { again[k] = body[k]; });
            again.confirm_submitted = true;
            return send(again);
        });
    }

    function restPostOnce(path, body) {
        var cfg = window.imsTimecardAdmin || {};
        return fetch(cfg.restUrl + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': cfg.nonce || ''
            },
            body: JSON.stringify(body)
        }).then(function (response) {
            return response.json().catch(function () {
                return {};
            }).then(function (data) {
                return { status: response.status, data: data };
            });
        });
    }

    function openCorrectionModal(punch) {
        var overlay = document.createElement('div');
        overlay.className = 'ims-tc-modal-overlay';
        var modal = document.createElement('div');
        modal.className = 'ims-tc-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');

        var title = document.createElement('h2');
        title.textContent = punch.employee + '（' + punch.workDate + '）の' + punch.punchType + 'を修正';
        modal.appendChild(title);

        var body = document.createElement('div');
        body.className = 'ims-tc-modal-body';
        modal.appendChild(body);

        var info = document.createElement('p');
        info.className = 'ims-tc-modal-info';
        info.textContent = '現在の打刻時刻：' + timeOnly(punch.punchedAt);
        body.appendChild(info);

        var dtLabel = document.createElement('label');
        dtLabel.className = 'ims-tc-modal-field';
        var dtSpan = document.createElement('span');
        dtSpan.textContent = '修正後の日時';
        dtLabel.appendChild(dtSpan);
        var dtInput = document.createElement('input');
        dtInput.type = 'datetime-local';
        if (punch.punchedAt) {
            dtInput.value = punch.punchedAt.replace(' ', 'T').substring(0, 16);
        }
        dtLabel.appendChild(dtInput);
        body.appendChild(dtLabel);

        var reasonLabel = document.createElement('label');
        reasonLabel.className = 'ims-tc-modal-field';
        var reasonSpan = document.createElement('span');
        reasonSpan.textContent = '修正理由';
        reasonLabel.appendChild(reasonSpan);
        var reasonInput = document.createElement('textarea');
        reasonInput.rows = 3;
        reasonLabel.appendChild(reasonInput);
        body.appendChild(reasonLabel);

        var errorEl = document.createElement('p');
        errorEl.className = 'ims-tc-modal-error';
        errorEl.hidden = true;
        body.appendChild(errorEl);

        var steps = buildSteps();
        steps.el.hidden = true;
        body.appendChild(steps.el);

        var actions = document.createElement('div');
        actions.className = 'ims-tc-modal-actions';
        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'button';
        cancelBtn.textContent = 'キャンセル';
        var submitBtn = document.createElement('button');
        submitBtn.type = 'button';
        submitBtn.className = 'button button-primary';
        submitBtn.textContent = '修正を登録する';
        actions.appendChild(cancelBtn);
        actions.appendChild(submitBtn);
        body.appendChild(actions);

        function close() {
            if (overlay.parentNode) {
                overlay.parentNode.removeChild(overlay);
            }
            document.removeEventListener('keydown', onKeydown);
        }
        function onKeydown(e) {
            if (e.key === 'Escape') {
                close();
            }
        }
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                close();
            }
        });
        document.addEventListener('keydown', onKeydown);
        cancelBtn.addEventListener('click', close);

        submitBtn.addEventListener('click', function () {
            var reason = reasonInput.value.trim();
            if (!dtInput.value || !reason) {
                errorEl.textContent = '修正後の日時と修正理由は必須です。';
                errorEl.hidden = false;
                return;
            }
            errorEl.hidden = true;
            submitBtn.disabled = true;
            cancelBtn.disabled = true;
            steps.el.hidden = false;
            steps.setStep(1);

            var correctedDatetime = dtInput.value.replace('T', ' ') + ':00';
            var cfg = window.imsTimecardAdmin || {};
            var path = (cfg.correctRoute || '').replace('{log_id}', punch.logId);

            steps.setStep(2);
            restPost(path, { corrected_datetime: correctedDatetime, reason: reason }).then(function (res) {
                var data = res.data || {};
                if (res.status >= 200 && res.status < 300 && data.ok) {
                    steps.setStep(3);
                    setTimeout(function () {
                        close();
                        window.location.reload();
                    }, 500);
                    return;
                }
                errorEl.textContent = data.message || '修正できませんでした。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
                steps.el.hidden = true;
            }).catch(function () {
                errorEl.textContent = '通信に失敗しました。もう一度お試しください。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
                steps.el.hidden = true;
            });
        });

        overlay.appendChild(modal);
        document.body.appendChild(overlay);
        dtInput.focus();
    }

    function openVoidModal(punch) {
        var overlay = document.createElement('div');
        overlay.className = 'ims-tc-modal-overlay';
        var modal = document.createElement('div');
        modal.className = 'ims-tc-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');

        var title = document.createElement('h2');
        title.textContent = punch.employee + '（' + punch.workDate + '）の' + punch.punchType + 'を取り消し';
        modal.appendChild(title);

        var body = document.createElement('div');
        body.className = 'ims-tc-modal-body';
        modal.appendChild(body);

        var info = document.createElement('p');
        info.className = 'ims-tc-modal-info';
        info.textContent = '打刻時刻：' + timeOnly(punch.punchedAt) + '（削除ではなく取消済みとして記録されます）';
        body.appendChild(info);

        var reasonLabel = document.createElement('label');
        reasonLabel.className = 'ims-tc-modal-field';
        var reasonSpan = document.createElement('span');
        reasonSpan.textContent = '取り消し理由';
        reasonLabel.appendChild(reasonSpan);
        var reasonInput = document.createElement('textarea');
        reasonInput.rows = 3;
        reasonLabel.appendChild(reasonInput);
        body.appendChild(reasonLabel);

        var errorEl = document.createElement('p');
        errorEl.className = 'ims-tc-modal-error';
        errorEl.hidden = true;
        body.appendChild(errorEl);

        var actions = document.createElement('div');
        actions.className = 'ims-tc-modal-actions';
        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'button';
        cancelBtn.textContent = 'キャンセル';
        var submitBtn = document.createElement('button');
        submitBtn.type = 'button';
        submitBtn.className = 'button button-primary';
        submitBtn.textContent = 'この打刻を取り消す';
        actions.appendChild(cancelBtn);
        actions.appendChild(submitBtn);
        body.appendChild(actions);

        function close() {
            if (overlay.parentNode) {
                overlay.parentNode.removeChild(overlay);
            }
            document.removeEventListener('keydown', onKeydown);
        }
        function onKeydown(e) {
            if (e.key === 'Escape') {
                close();
            }
        }
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                close();
            }
        });
        document.addEventListener('keydown', onKeydown);
        cancelBtn.addEventListener('click', close);

        submitBtn.addEventListener('click', function () {
            var reason = reasonInput.value.trim();
            if (!reason) {
                errorEl.textContent = '取り消し理由は必須です。';
                errorEl.hidden = false;
                return;
            }
            errorEl.hidden = true;
            submitBtn.disabled = true;
            cancelBtn.disabled = true;

            var cfg = window.imsTimecardAdmin || {};
            var path = (cfg.voidRoute || '').replace('{log_id}', punch.logId);

            restPost(path, { reason: reason }).then(function (res) {
                var data = res.data || {};
                if (res.status >= 200 && res.status < 300 && data.ok) {
                    close();
                    window.location.reload();
                    return;
                }
                errorEl.textContent = data.message || '取り消せませんでした。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
            }).catch(function () {
                errorEl.textContent = '通信に失敗しました。もう一度お試しください。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
            });
        });

        overlay.appendChild(modal);
        document.body.appendChild(overlay);
    }

    /** A24：社員を選んで打刻を追加する。 */
    function openAddModal() {
        var cfg = window.imsTimecardAdmin || {};
        var overlay = document.createElement('div');
        overlay.className = 'ims-tc-modal-overlay';
        var modal = document.createElement('div');
        modal.className = 'ims-tc-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');

        var title = document.createElement('h2');
        title.textContent = '打刻を追加する';
        modal.appendChild(title);

        var body = document.createElement('div');
        body.className = 'ims-tc-modal-body';
        modal.appendChild(body);

        var info = document.createElement('p');
        info.className = 'ims-tc-modal-info';
        info.textContent = '押し忘れた打刻を、社員に代わって追加します。追加した記録は修正履歴に「追加」として、あなたの名前と理由つきで残ります。';
        body.appendChild(info);

        function field(labelText, input) {
            var label = document.createElement('label');
            label.className = 'ims-tc-modal-field';
            var span = document.createElement('span');
            span.textContent = labelText;
            label.appendChild(span);
            label.appendChild(input);
            body.appendChild(label);
            return input;
        }

        var userSelect = document.createElement('select');
        var placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = '社員を選んでください';
        userSelect.appendChild(placeholder);
        (cfg.employees || []).forEach(function (e) {
            var opt = document.createElement('option');
            opt.value = String(e.id);
            opt.textContent = e.label;
            userSelect.appendChild(opt);
        });
        field('社員', userSelect);

        var dateInput = document.createElement('input');
        dateInput.type = 'date';
        if (cfg.today) {
            dateInput.max = cfg.today;
        }
        field('対象日（どの日の勤務か）', dateInput);

        var typeSelect = document.createElement('select');
        Object.keys(cfg.punchTypes || {}).forEach(function (key) {
            var opt = document.createElement('option');
            opt.value = key;
            opt.textContent = cfg.punchTypes[key];
            typeSelect.appendChild(opt);
        });
        field('打刻の種類', typeSelect);

        var dtInput = document.createElement('input');
        dtInput.type = 'datetime-local';
        field('打刻の日時', dtInput);

        var rangeNote = document.createElement('p');
        rangeNote.className = 'ims-tc-modal-info';
        rangeNote.textContent = '日時は、対象日の 0:00 から翌日の 12:00 までで入れられます（夜勤明けの退勤は翌日の日時で入れます）。';
        body.appendChild(rangeNote);

        // 対象日を選んだら、日時の入力範囲と初期値をその日に合わせる（入力の手がかり。実際の拒否はサーバー側）
        dateInput.addEventListener('change', function () {
            if (!/^\d{4}-\d{2}-\d{2}$/.test(dateInput.value)) {
                return;
            }
            var d = new Date(dateInput.value + 'T00:00:00');
            d.setDate(d.getDate() + 1);
            var next = d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
            dtInput.min = dateInput.value + 'T00:00';
            dtInput.max = next + 'T12:00';
            if (!dtInput.value || dtInput.value.substring(0, 10) !== dateInput.value) {
                dtInput.value = dateInput.value + 'T09:00';
            }
        });

        var reasonInput = document.createElement('textarea');
        reasonInput.rows = 3;
        reasonInput.placeholder = '例：出勤の押し忘れ（本人から申し出あり）';
        field('追加の理由', reasonInput);

        var errorEl = document.createElement('p');
        errorEl.className = 'ims-tc-modal-error';
        errorEl.hidden = true;
        body.appendChild(errorEl);

        var actions = document.createElement('div');
        actions.className = 'ims-tc-modal-actions';
        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'button';
        cancelBtn.textContent = 'キャンセル';
        var submitBtn = document.createElement('button');
        submitBtn.type = 'button';
        submitBtn.className = 'button button-primary';
        submitBtn.textContent = '追加する';
        actions.appendChild(cancelBtn);
        actions.appendChild(submitBtn);
        body.appendChild(actions);

        function close() {
            if (overlay.parentNode) {
                overlay.parentNode.removeChild(overlay);
            }
            document.removeEventListener('keydown', onKeydown);
        }
        function onKeydown(e) {
            if (e.key === 'Escape') {
                close();
            }
        }
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                close();
            }
        });
        document.addEventListener('keydown', onKeydown);
        cancelBtn.addEventListener('click', close);

        submitBtn.addEventListener('click', function () {
            var reason = reasonInput.value.trim();
            if (!userSelect.value || !dateInput.value || !dtInput.value || !reason) {
                errorEl.textContent = '社員・対象日・打刻の日時・追加の理由を入力してください。';
                errorEl.hidden = false;
                return;
            }
            errorEl.hidden = true;
            submitBtn.disabled = true;
            cancelBtn.disabled = true;

            restPost(cfg.addRoute || '', {
                user_id: parseInt(userSelect.value, 10),
                work_date: dateInput.value,
                punch_type: typeSelect.value,
                punched_at: dtInput.value.replace('T', ' ') + ':00',
                reason: reason
            }).then(function (res) {
                var data = res.data || {};
                if (res.status >= 200 && res.status < 300 && data.ok) {
                    close();
                    window.alert(data.message || '打刻を追加しました。');
                    window.location.reload();
                    return;
                }
                errorEl.textContent = data.message || '追加できませんでした。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
            }).catch(function () {
                errorEl.textContent = '通信に失敗しました。もう一度お試しください。';
                errorEl.hidden = false;
                submitBtn.disabled = false;
                cancelBtn.disabled = false;
            });
        });

        overlay.appendChild(modal);
        document.body.appendChild(overlay);
        userSelect.focus();
    }

    function buildSteps() {
        var el = document.createElement('ol');
        el.className = 'ims-tc-modal-steps';
        var items = ['修正内容を記録', 'データベースを更新', '画面に反映'].map(function (text) {
            var li = document.createElement('li');
            li.textContent = text;
            el.appendChild(li);
            return li;
        });
        return {
            el: el,
            setStep: function (n) {
                items.forEach(function (li, idx) {
                    li.classList.toggle('is-done', idx < n);
                    li.classList.toggle('is-active', idx === n - 1);
                });
            }
        };
    }

    /** サーバー文字列 'Y-m-d H:i:s' から HH:MM だけを切り出す（再パースしない）。 */
    function timeOnly(punchedAt) {
        return punchedAt && punchedAt.length >= 16 ? punchedAt.substring(11, 16) : '--:--';
    }
})();
