(function () {
    var frame = document.querySelector('.caidel-form-frame[data-use-external="true"]');

    if (!frame) {
        return;
    }

    var target = document.querySelector('main .no-results, main .not-found, main#main, main.site-main, #main');

    if (target && !target.contains(frame)) {
        target.insertBefore(frame, target.firstChild);
    }
})();
