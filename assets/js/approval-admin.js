/**
 * 稟議管理（管理画面）。管理者取消の前に確かめる（Phase 5l-2）。
 */
(function () {
	'use strict';
	document.querySelectorAll('form[data-ims-confirm]').forEach(function (form) {
		form.addEventListener('submit', function (e) {
			if (!window.confirm(form.getAttribute('data-ims-confirm'))) {
				e.preventDefault();
			}
		});
	});
})();
