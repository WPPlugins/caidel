(function () {
    if (typeof window.caidelFrontend === 'undefined') {
        return;
    }

    var config = window.caidelFrontend;

    if (!config.projectId || !config.providerId) {
        return;
    }

    function createFrame(placement) {
        var frame = document.createElement('div');
        frame.className = 'caidel-form-frame';
        frame.setAttribute('data-project-id', config.projectId);
        frame.setAttribute('data-provider-id', config.providerId);
        frame.setAttribute('data-placement', placement);

        if (config.minHeight) {
            frame.setAttribute('data-min-height', config.minHeight);
        }

        if (config.maxHeight || config.height) {
            frame.setAttribute('data-height', config.maxHeight || config.height);
        }

        return frame;
    }

    function insertFrame(target, frame, position) {
        if (!target || !frame || !target.parentNode) {
            return;
        }

        switch (position) {
            case 'after':
                if (target.nextSibling) {
                    target.parentNode.insertBefore(frame, target.nextSibling);
                } else {
                    target.parentNode.appendChild(frame);
                }
                break;
            case 'prepend':
                target.insertBefore(frame, target.firstChild);
                break;
            case 'append':
                target.appendChild(frame);
                break;
            case 'before':
            default:
                target.parentNode.insertBefore(frame, target);
                break;
        }
    }

    function ensurePlacement(placement) {
        if (document.querySelector('.caidel-form-frame[data-placement="' + placement + '"]')) {
            return;
        }

        var targetSets = config.targets && config.targets[placement];

        if (!targetSets || !targetSets.length) {
            return;
        }

        for (var i = 0; i < targetSets.length; i++) {
            var targetConfig = targetSets[i];
            var nodes = document.querySelectorAll(targetConfig.selector);

            if (!nodes.length) {
                continue;
            }

            insertFrame(nodes[0], createFrame(placement), targetConfig.position);
            break;
        }
    }

    function ensureAll() {
        if (!Array.isArray(config.placements)) {
            return;
        }

        config.placements.forEach(function (placement) {
            ensurePlacement(placement);
        });
    }

    document.addEventListener('DOMContentLoaded', ensureAll);

    if (window.MutationObserver) {
        var observer = new MutationObserver(function () {
            ensureAll();
        });

        observer.observe(document.documentElement, { childList: true, subtree: true });
    }
})();
