/**
 * 申請・承認画面（05 §5.1。5f-1・5f-2・5g）。
 * ・「申請の種類」でフォームを切り替える（ページの再読み込みなし。§3.1）。入力があれば確認し、入力は消す。
 * ・有給の区分で、時間休の時間帯・終了日の表示を切り替える（半日・時間休は1日だけ）。
 * ・残業の終了時刻が開始時刻より前なら「翌日」と添える。
 * ・「下書き保存」は REST（ims/v1/approval/drafts）へ送り、成功したら下書きを開き直す。
 * ・「提出する」は確認のうえ REST（ims/v1/approval/submit、下書きなら approval/drafts/{id}/submit）へ送る。
 *   承認ルートが決まらない種類では押せないようにする（最終判断はサーバー）。
 * ・下書きの削除。
 * ・差し戻しの再提出（?resubmit=ID。approval/applications/{id}/submit）。種類は変えられない。
 * ・申請履歴の「取り下げる」（理由は任意。approval/applications/{id}/withdraw）。
 * ・承認待ちの決裁（承認・差し戻し・却下。approval/applications/{id}/decide）。差し戻し・却下はコメント必須。
 * ・経費精算の領収書（5m-1）：ファイルを選ぶかドラッグするとすぐ REST（approval/receipts）へ送り、返ってきた
 *   token を隠し項目（receipt_file）に入れる。形式・大きさは先にここでも見る（正本はサーバー）。
 * 入力チェックの正本はサーバー（ApprovalFormDefinition）。ここでは表示を整えるだけ。
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    if (typeof imsPortal === 'undefined') {
      return;
    }
    initDraftDelete();
    initWithdraw();
    initDecide();

    var form = document.getElementById('ap-form');
    if (!form) {
      return;
    }
    var select = document.getElementById('ap-type');
    var actions = form.querySelector('.ap-actions');
    var lastType = select.value;

    function fieldsetFor(typeId) {
      var opt = select.querySelector('option[value="' + typeId + '"]');
      return opt && opt.dataset.form ? form.querySelector('.ap-fields[data-form="' + opt.dataset.form + '"]') : null;
    }

    function show(typeId) {
      form.querySelectorAll('.ap-fields').forEach(function (fs) { fs.hidden = true; });
      form.querySelectorAll('.ap-route').forEach(function (r) { r.hidden = r.dataset.type !== typeId; });
      var fs = fieldsetFor(typeId);
      if (fs) {
        fs.hidden = false;
        syncLeave(fs);
        syncOvernight(fs);
      }
      actions.hidden = !fs;
      var route = form.querySelector('.ap-route[data-type="' + typeId + '"]');
      var routeOk = !!route && route.dataset.routeOk === '1';
      document.getElementById('ap-submit').disabled = !routeOk;
      document.getElementById('ap-submit-blocked').hidden = routeOk || !fs;
    }

    function hasInput(fs) {
      if (!fs) { return false; }
      return Array.prototype.some.call(fs.querySelectorAll('input, textarea, select'), function (el) {
        return el.type === 'radio' ? el.checked : el.value.trim() !== '';
      });
    }

    function clear(fs) {
      if (!fs) { return; }
      fs.querySelectorAll('input, textarea, select').forEach(function (el) {
        if (!el.name) { return; } // 領収書のファイル選択欄（中身は token で送る）
        if (el.type === 'radio') { el.checked = false; } else { el.value = ''; }
      });
      fs.querySelectorAll('[data-receipt]').forEach(resetReceipt);
      clearErrors();
    }

    select.addEventListener('change', function () {
      var prev = fieldsetFor(lastType);
      if (hasInput(prev) && !window.confirm('入力中の内容はクリアされます。よろしいですか？')) {
        select.value = lastType;
        return;
      }
      clear(prev);
      lastType = select.value;
      show(select.value);
    });

    // 有給の区分：時間休なら時間帯を出す。全日以外は終了日を隠す（開始日と同じ日にする）。
    function syncLeave(fs) {
      if (fs.dataset.form !== 'paid_leave') { return; }
      var checked = fs.querySelector('input[name="leave_type"]:checked');
      var type = checked ? checked.value : '';
      fs.querySelectorAll('[data-show-when]').forEach(function (el) {
        var when = el.dataset.showWhen;
        el.hidden = when === 'hourly' ? type !== 'hourly' : (type !== '' && type !== 'full');
      });
    }

    function syncOvernight(fs) {
      if (fs.dataset.form !== 'overtime') { return; }
      var s = fs.querySelector('[name="overtime_start_time"]').value;
      var e = fs.querySelector('[name="overtime_end_time"]').value;
      var hint = fs.querySelector('[data-overnight]');
      if (hint) { hint.hidden = !(s && e && e < s); }
    }

    form.addEventListener('change', function (e) {
      var fs = e.target.closest('.ap-fields');
      if (!fs) { return; }
      syncLeave(fs);
      syncOvernight(fs);
    });

    function collect(fs) {
      var fields = {};
      fs.querySelectorAll('input, textarea, select').forEach(function (el) {
        if (el.type === 'radio') {
          if (el.checked) { fields[el.name] = el.value; } else if (!(el.name in fields)) { fields[el.name] = ''; }
        } else {
          fields[el.name] = el.value;
        }
      });
      if (fs.dataset.form === 'paid_leave' && fields.leave_type && fields.leave_type !== 'full') {
        fields.leave_end_date = fields.leave_start_date; // 半日・時間休は1日だけ
      }
      return fields;
    }

    function clearErrors() {
      form.querySelectorAll('.ap-error').forEach(function (p) { p.hidden = true; p.textContent = ''; });
      form.querySelectorAll('.has-error').forEach(function (el) { el.classList.remove('has-error'); });
    }

    function showErrors(errors, message) {
      var fs = fieldsetFor(select.value);
      var first = null;
      Object.keys(errors || {}).forEach(function (name) {
        var p = (fs && fs.querySelector('[data-error-for="' + name + '"]')) || form.querySelector('[data-error-for="_form"]');
        if (!p) { return; }
        p.textContent = errors[name];
        p.hidden = false;
        var field = p.closest('.ap-field');
        if (field) {
          field.classList.add('has-error');
          if (field.hidden) { field.hidden = false; }
        }
        first = first || p;
      });
      if (!first) {
        var top = form.querySelector('[data-error-for="_form"]');
        top.textContent = message || '送信できませんでした。';
        top.hidden = false;
        first = top;
      }
      first.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // 入力欄で Enter を押しても送らない（先頭の「提出する」が押された扱いになるのを防ぐ）
    form.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target.tagName === 'INPUT') { e.preventDefault(); }
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var fs = fieldsetFor(select.value);
      if (!fs) { return; }
      var isSubmit = e.submitter ? e.submitter.dataset.action === 'submit' : false;
      var resubmitId = form.dataset.resubmitId;
      if (!isSubmit && resubmitId) { return; }
      var question = resubmitId
        ? 'この内容で再提出します。承認は最初のステップからやり直しになります。よろしいですか？'
        : 'この内容で提出します。提出したあとは、取り下げるまで内容を変えられません。よろしいですか？';
      if (isSubmit && !window.confirm(question)) {
        return;
      }
      clearErrors();
      var buttons = actions.querySelectorAll('button');
      var routeDisabled = document.getElementById('ap-submit').disabled;
      buttons.forEach(function (b) { b.disabled = true; });
      var id = form.dataset.draftId;
      var path = isSubmit
        ? (resubmitId ? 'approval/applications/' + resubmitId + '/submit' : (id ? 'approval/drafts/' + id + '/submit' : 'approval/submit'))
        : 'approval/drafts' + (id ? '/' + id : '');
      request('POST', path, {
        approval_type_id: parseInt(select.value, 10),
        fields: collect(fs)
      }).then(function (res) {
        window.location.href = withArgs(imsApproval.pageUrl, isSubmit ? { submitted: res.id } : { draft: res.id, saved: 1 });
      }).catch(function (err) {
        buttons.forEach(function (b) { b.disabled = false; });
        document.getElementById('ap-submit').disabled = routeDisabled;
        showErrors(err.errors, err.message);
      });
    });

    form.querySelectorAll('[data-receipt]').forEach(function (box) { initReceipt(box, showReceiptError); });

    function showReceiptError(box, message) {
      var p = box.querySelector('.ap-error');
      p.textContent = message;
      p.hidden = !message;
      box.classList.toggle('has-error', !!message);
    }

    if (select.value) {
      show(select.value);
    }
  });

  var RECEIPT_TYPES = ['image/jpeg', 'image/png', 'application/pdf'];

  function initReceipt(box, showError) {
    var input = box.querySelector('.ap-receipt-input');
    var drop = box.querySelector('[data-receipt-drop]');

    function upload(file) {
      if (!file) { return; }
      showError(box, '');
      if (file.type && RECEIPT_TYPES.indexOf(file.type) === -1) {
        showError(box, '領収書は JPEG・PNG・PDF のファイルにしてください。');
        return;
      }
      if (imsApproval.receiptMaxBytes && file.size > imsApproval.receiptMaxBytes) {
        showError(box, 'ファイルが大きすぎます。' + imsApproval.receiptMaxLabel + 'までのファイルにしてください。');
        return;
      }
      var status = box.querySelector('[data-receipt-status]');
      status.textContent = '「' + file.name + '」を送っています…';
      status.hidden = false;
      box.classList.add('is-uploading');
      var body = new FormData();
      body.append('file', file);
      fetch(imsPortal.restUrl + 'approval/receipts', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': imsPortal.nonce },
        body: body
      }).then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (data) {
          if (!r.ok || !data.ok) {
            throw { message: (data.errors && data.errors.receipt_file) || data.message || 'ファイルを送れませんでした。もう一度お試しください。' };
          }
          return data;
        });
      }).then(function (data) {
        box.querySelector('input[type="hidden"]').value = data.token;
        box.querySelector('[data-receipt-name]').textContent = data.name + '（' + data.size_label + '）';
        box.querySelector('[data-receipt-current]').hidden = false;
        var saved = box.querySelector('[data-receipt-saved-link]');
        if (saved) { saved.remove(); } // 保存済みのファイルとは別物になったので「開く」は消す
        box.querySelector('[data-receipt-pick-label]').textContent = '別のファイルに差し替える';
      }).catch(function (err) {
        showError(box, err.message);
      }).then(function () {
        status.hidden = true;
        box.classList.remove('is-uploading');
        input.value = '';
      });
    }

    input.addEventListener('change', function () { upload(input.files[0]); });
    ['dragenter', 'dragover'].forEach(function (name) {
      drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.add('is-dragover'); });
    });
    ['dragleave', 'drop'].forEach(function (name) {
      drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.remove('is-dragover'); });
    });
    drop.addEventListener('drop', function (e) {
      var files = e.dataTransfer && e.dataTransfer.files;
      if (files && files.length > 1) {
        showError(box, '領収書は1つだけ添付できます。何枚もあるときは、1つの PDF にまとめてください。');
        return;
      }
      upload(files && files[0]);
    });
  }

  function resetReceipt(box) {
    box.querySelector('input[type="hidden"]').value = '';
    box.querySelector('[data-receipt-current]').hidden = true;
    box.querySelector('[data-receipt-name]').textContent = '';
    var saved = box.querySelector('[data-receipt-saved-link]');
    if (saved) { saved.remove(); }
    box.querySelector('[data-receipt-pick-label]').textContent = 'ファイルを選ぶ';
  }

  function initDraftDelete() {
    document.querySelectorAll('.ap-draft-delete').forEach(function (button) {
      button.addEventListener('click', function () {
        if (!window.confirm('この下書きを削除します。元に戻せません。よろしいですか？')) {
          return;
        }
        button.disabled = true;
        request('DELETE', 'approval/drafts/' + button.dataset.id).then(function () {
          var form = document.getElementById('ap-form');
          if (form && form.dataset.draftId === button.dataset.id) {
            window.location.href = imsApproval.pageUrl;
          } else {
            window.location.reload();
          }
        }).catch(function (err) {
          button.disabled = false;
          window.alert(err.message || '削除できませんでした。');
        });
      });
    });
  }

  function initWithdraw() {
    document.querySelectorAll('.ap-withdraw-open').forEach(function (button) {
      var panel = document.getElementById(button.getAttribute('aria-controls'));
      if (!panel) { return; }
      button.setAttribute('aria-expanded', 'false');
      button.addEventListener('click', function () {
        panel.hidden = false;
        button.setAttribute('aria-expanded', 'true');
        panel.querySelector('textarea').focus();
      });
      panel.querySelector('.ap-withdraw-cancel').addEventListener('click', function () {
        panel.hidden = true;
        button.setAttribute('aria-expanded', 'false');
        button.focus();
      });
      panel.addEventListener('submit', function (e) {
        e.preventDefault();
        var submit = panel.querySelector('button[type="submit"]');
        var error = panel.querySelector('[data-error-for="comment"]');
        error.hidden = true;
        submit.disabled = true;
        request('POST', 'approval/applications/' + panel.dataset.id + '/withdraw', {
          comment: panel.querySelector('textarea').value
        }).then(function () {
          window.location.href = withArgs(imsApproval.pageUrl, { tab: 'history', withdrawn: panel.dataset.id, open: panel.dataset.id });
        }).catch(function (err) {
          submit.disabled = false;
          error.textContent = (err.errors && err.errors.comment) || err.message;
          error.hidden = false;
        });
      });
    });
  }

  function initDecide() {
    var panel = document.getElementById('ap-decide');
    if (!panel || panel.tagName !== 'FORM') { return; }
    var comment = panel.querySelector('textarea');
    var commentError = panel.querySelector('[data-error-for="comment"]');
    var formError = panel.querySelector('[data-error-for="_form"]');
    var questions = {
      approve: 'この申請を承認します。よろしいですか？',
      reject: 'この申請を差し戻します。よろしいですか？',
      dismiss: 'この申請を却下します。却下すると申請者は再提出できません。よろしいですか？'
    };

    panel.addEventListener('submit', function (e) {
      e.preventDefault();
      var action = e.submitter ? e.submitter.dataset.action : '';
      if (!questions[action]) { return; }
      commentError.hidden = true;
      formError.hidden = true;
      if (action !== 'approve' && comment.value.replace(/[\s\u3000]+/g, '') === '') {
        commentError.textContent = 'コメントの入力が必須です。差し戻し・却下の理由を書いてください。';
        commentError.hidden = false;
        comment.focus();
        return;
      }
      if (!window.confirm(questions[action])) { return; }
      var buttons = panel.querySelectorAll('button');
      buttons.forEach(function (b) { b.disabled = true; });
      request('POST', 'approval/applications/' + panel.dataset.id + '/decide', {
        action: action,
        comment: comment.value,
        step: parseInt(panel.dataset.step, 10),
        submitted_at: panel.dataset.submittedAt
      }).then(function () {
        window.location.href = withArgs(imsApproval.pageUrl, { tab: 'review', decided: panel.dataset.id });
      }).catch(function (err) {
        buttons.forEach(function (b) { b.disabled = false; });
        var target = err.errors && err.errors.comment ? commentError : formError;
        target.textContent = (err.errors && err.errors.comment) || err.message;
        target.hidden = false;
      });
    });
  }

  function withArgs(url, args) {
    var u = new URL(url, window.location.href);
    Object.keys(args).forEach(function (k) { u.searchParams.set(k, args[k]); });
    return u.toString();
  }

  function request(method, path, body) {
    return fetch(imsPortal.restUrl + path, {
      method: method,
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': imsPortal.nonce },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (data) {
        if (!r.ok || !data.ok) {
          throw { message: data.message || '通信に失敗しました。時間をおいてもう一度お試しください。', errors: data.errors || {} };
        }
        return data;
      });
    });
  }
})();
