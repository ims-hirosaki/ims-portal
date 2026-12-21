/**
 * 「交通費」「車両借り上げ」タブ（04 §4.1。4f・4h・4m）の書き込み操作：事業の選択・往復/片道の変更、借り上げの追加・修正・削除。
 *
 * 保存は Fetch API で REST（Module\Travel\RestController）へ送り、成功したらページを再読み込みして
 * サーバー側の描画結果（金額・色・集計）をそのまま反映する（03 の勤務表グリッドと同じ方式）。
 * imsPortal（restUrl・nonce）は core の Assets が localize 済み。
 */
(function () {
  'use strict';

  document.addEventListener('DOMContentLoaded', function () {
    if (typeof imsPortal === 'undefined') {
      return;
    }
    initVehicle();

    var table = document.querySelector('.tv-table');
    if (!table || !document.querySelector('.tv-select')) {
      return;
    }

    // 往路・復路の分割（4t）：分ける／分けるのをやめる
    table.addEventListener('click', function (e) {
      var split = e.target.closest('.tv-split');
      var merge = e.target.closest('.tv-merge');
      var button = split || merge;
      if (!button) {
        return;
      }
      var message = split
        ? 'この日の通勤を往路と復路に分けます。分けると、往路・復路それぞれに事業を選べます（金額は往復の半分ずつ）。よろしいですか？'
        : '往路・復路に分けるのをやめて、1件の往復に戻します。事業は往路の事業にそろえます。よろしいですか？';
      if (!window.confirm(message)) {
        return;
      }
      button.disabled = true;
      request('POST', 'travel/commute/' + button.dataset.id + (split ? '/split' : '/merge'), {}, function () { button.disabled = false; });
    });

    table.addEventListener('change', function (e) {
      var select = e.target.closest('.tv-select');
      if (!select || !select.value) {
        return;
      }
      var body = {};
      body[select.dataset.field] = select.dataset.field === 'business_id' ? parseInt(select.value, 10) : select.value;
      save(select, body);
    });
  });

  // ── 車両借り上げ（4h）：区間の追加・削除 ──────────────────

  function initVehicle() {
    var form = document.getElementById('tv-vehicle-form');
    if (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var data = new FormData(form);
        var body = {
          date: data.get('date'),
          route_from: data.get('route_from'),
          route_to: data.get('route_to'),
          distance_km: data.get('distance_km'),
          is_round_trip: data.get('is_round_trip') ? 1 : 0,
          business_id: parseInt(data.get('business_id'), 10) || 0,
        };
        var button = form.querySelector('.tv-submit');
        var id = data.get('id');
        button.disabled = true;
        // 修正中なら既存の行を更新、そうでなければ追加
        request('POST', id ? 'travel/vehicle/' + id : 'travel/vehicle', body, function () { button.disabled = false; });
      });
    }

    var cancel = form ? form.querySelector('.tv-cancel') : null;
    if (cancel) {
      cancel.addEventListener('click', function () { setEditing(form, null); });
    }

    document.addEventListener('click', function (e) {
      var edit = e.target.closest('.tv-edit');
      if (edit && form) {
        setEditing(form, edit.dataset);
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
      }
      var button = e.target.closest('.tv-delete');
      if (!button) {
        return;
      }
      if (!window.confirm('この借り上げを削除します。よろしいですか？')) {
        return;
      }
      button.disabled = true;
      request('DELETE', 'travel/vehicle/' + button.dataset.id, null, function () { button.disabled = false; });
    });
  }

  // 追加フォームを「修正」モードにする（row が null なら追加モードに戻す）。
  function setEditing(form, row) {
    var editing = row !== null;
    form.elements.id.value = editing ? row.id : '';
    form.elements.date.value = editing ? row.date : '';
    form.elements.route_from.value = editing ? row.from : '';
    form.elements.route_to.value = editing ? row.to : '';
    form.elements.distance_km.value = editing ? row.km : '';
    form.elements.is_round_trip.checked = editing && row.round === '1';
    setBusinessOption(form.elements.business_id, editing ? row : null);
    form.elements.business_id.value = editing ? row.business : '';
    form.querySelector('#tv-form-title').textContent = editing ? '区間を修正' : '区間を追加';
    form.querySelector('.tv-submit').textContent = editing ? '修正を保存する' : '追加する';
    form.querySelector('.tv-cancel').hidden = !editing;
  }

  // 修正する行の事業が停止中で選択肢に無いときは「（停止中）事業名」を一時的に足す（修正管理表 A44）。
  // 追加モードに戻すとき（row が null）は、足した選択肢を取り除く。
  function setBusinessOption(select, row) {
    Array.prototype.slice.call(select.querySelectorAll('option[data-temporary]')).forEach(function (opt) {
      select.removeChild(opt);
    });
    if (row === null || !row.business || row.business === '0') {
      return;
    }
    if (select.querySelector('option[value="' + row.business + '"]')) {
      return;
    }
    var opt = document.createElement('option');
    opt.value = row.business;
    var name = row.businessName || '';
    opt.textContent = name.charAt(0) === '（' ? name : '（停止中）' + name;
    opt.setAttribute('data-temporary', '1');
    select.appendChild(opt);
  }

  // 成功したらページを再読み込み。失敗したらメッセージを出して onFail を呼ぶ。
  function request(method, route, body, onFail) {
    var options = { method: method, headers: { 'X-WP-Nonce': imsPortal.nonce } };
    if (body !== null) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }
    fetch(imsPortal.restUrl + route, options)
      .then(function (response) {
        return response.json().then(function (data) {
          return { ok: response.ok && data && data.ok, data: data };
        });
      })
      .then(function (res) {
        if (res.ok) {
          window.location.reload();
          return;
        }
        window.alert(res.data.message || '保存に失敗しました。');
        onFail();
      })
      .catch(function () {
        window.alert('通信に失敗しました。時間をおいて再度お試しください。');
        onFail();
      });
  }

  function save(select, body) {
    var previous = select.dataset.current;
    select.disabled = true;
    fetch(imsPortal.restUrl + 'travel/commute/' + select.dataset.id, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': imsPortal.nonce },
      body: JSON.stringify(body),
    })
      .then(function (response) {
        return response.json().then(function (data) {
          return { ok: response.ok && data && data.ok, data: data };
        });
      })
      .then(function (res) {
        if (res.ok) {
          window.location.reload();
          return;
        }
        window.alert(res.data.message || '保存に失敗しました。');
        select.value = previous;
        select.disabled = false;
      })
      .catch(function () {
        window.alert('通信に失敗しました。時間をおいて再度お試しください。');
        select.value = previous;
        select.disabled = false;
      });
  }
})();
