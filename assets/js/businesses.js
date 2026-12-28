/* 事業マスタ画面（5ab-13）：文字の色の見本を、入力に合わせて出し直す。
   自動の色・見づらいかどうかの判定はサーバー（BusinessTextColor）で行う。 */
(function () {
  'use strict';
  var box = document.querySelector('[data-ims-biz-text]');
  if (!box) { return; }
  var form = box.closest('form');
  var background = form.elements.color_code;
  var text = form.elements.text_color;
  var name = form.elements.business_name;
  var sample = box.querySelector('[data-ims-biz-sample]');
  var warn = box.querySelector('[data-ims-biz-warn]');
  var timer = null;
  var latest = 0;

  function isAuto() { return form.elements.text_color_mode.value !== 'custom'; }

  function ask() {
    var turn = ++latest;
    var auto = isAuto();
    var body = new FormData();
    body.append('action', 'ims_business_color_preview');
    body.append('_ajax_nonce', box.dataset.nonce);
    body.append('color_code', background.value);
    body.append('text_color', auto ? '' : text.value);
    fetch(box.dataset.url, { method: 'POST', credentials: 'same-origin', body: body })
      .then(function (res) { return res.json(); })
      .then(function (json) {
        if (turn !== latest || !json || !json.success) { return; } // 古い返事は捨てる
        sample.style.color = json.data.text_color;
        if (auto) { text.value = json.data.text_color.toLowerCase(); }
        warn.textContent = json.data.hard_to_read ? warn.dataset.message : '';
      })
      .catch(function () { /* 見本が出し直せないだけなので、保存はそのままできる */ });
  }

  function update() {
    var auto = isAuto();
    box.classList.toggle('is-auto', auto);
    sample.style.background = background.value;
    if (!auto) { sample.style.color = text.value; }
    clearTimeout(timer);
    timer = setTimeout(ask, 150);
  }

  background.addEventListener('input', update);
  text.addEventListener('input', update);
  form.querySelectorAll('[name="text_color_mode"]').forEach(function (radio) { radio.addEventListener('change', update); });
  name.addEventListener('input', function () { sample.textContent = name.value || '事業名'; });
  box.classList.toggle('is-auto', isAuto());
}());
