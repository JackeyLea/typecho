(function () {
    'use strict';

    function getLanguage(code) {
        var className = code.className || '';
        var match = className.match(/\b(?:language|lang)-([a-z0-9_+#.-]+)\b/i);
        return match ? match[1].toLowerCase() : '';
    }

    function copy(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text);
        }

        return new Promise(function (resolve, reject) {
            var area = document.createElement('textarea');
            area.value = text;
            area.setAttribute('readonly', '');
            area.style.position = 'fixed';
            area.style.top = '-9999px';
            document.body.appendChild(area);
            area.select();

            try {
                document.execCommand('copy') ? resolve() : reject(new Error('copy failed'));
            } catch (error) {
                reject(error);
            } finally {
                document.body.removeChild(area);
            }
        });
    }

    function enhance(pre) {
        if (!pre || pre.classList.contains('code-has-toolbar')) {
            return;
        }

        var code = pre.querySelector('code');

        if (!code) {
            return;
        }

        var wrapper = document.createElement('div');
        wrapper.className = 'code-block';
        pre.parentNode.insertBefore(wrapper, pre);
        wrapper.appendChild(pre);

        var toolbar = document.createElement('div');
        toolbar.className = 'code-toolbar';

        var label = document.createElement('span');
        label.className = 'code-lang';
        label.textContent = getLanguage(code) || 'text';

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'code-copy';
        button.textContent = '复制';
        button.setAttribute('aria-label', '复制代码');

        button.addEventListener('click', function () {
            copy(code.textContent || '').then(function () {
                button.textContent = '已复制';
                button.classList.add('copied');
                window.setTimeout(function () {
                    button.textContent = '复制';
                    button.classList.remove('copied');
                }, 1600);
            }).catch(function () {
                button.textContent = '复制失败';
                window.setTimeout(function () {
                    button.textContent = '复制';
                }, 1600);
            });
        });

        toolbar.appendChild(label);
        toolbar.appendChild(button);
        wrapper.appendChild(toolbar);
        pre.classList.add('code-has-toolbar');
    }

    function init() {
        document.querySelectorAll('pre > code').forEach(function (code) {
            enhance(code.parentNode);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
