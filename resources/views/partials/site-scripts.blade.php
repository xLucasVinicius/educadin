{{--
  Comportamento das páginas públicas, sem dependências:
  botão de tema, entrada das seções ao rolar e contadores de valor.
  Carregado uma única vez, mesmo com wire:navigate.
--}}
<script data-navigate-once>
    (function () {
        if (window.__educadinSite) return;
        window.__educadinSite = true;

        var KEY = 'educadin.theme';
        var root = document.documentElement;
        var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
        var system = window.matchMedia('(prefers-color-scheme: dark)');

        function saved() {
            try { return localStorage.getItem(KEY); } catch (e) { return null; }
        }

        function sync() {
            var dark = root.classList.contains('dark');
            document.querySelectorAll('[data-theme-toggle]').forEach(function (button) {
                button.setAttribute('aria-pressed', dark ? 'true' : 'false');
            });
        }

        function applyTheme() {
            var choice = saved();
            root.classList.add('js');

            // Páginas do sistema ainda não redesenhadas ficam sempre no escuro.
            if (document.body && document.body.hasAttribute('data-force-dark')) {
                root.classList.add('dark');
                sync();
                return;
            }
            root.classList.toggle('dark', choice ? choice === 'dark' : system.matches);
            sync();
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-theme-toggle]');
            if (! button) return;

            var dark = ! root.classList.contains('dark');

            function swap() {
                // Sem transições de cor durante a troca: tudo muda junto, no mesmo quadro.
                root.classList.add('theme-instant');
                root.classList.toggle('dark', dark);
                try { localStorage.setItem(KEY, dark ? 'dark' : 'light'); } catch (e) {}
                document.cookie = 'educadin_theme=' + (dark ? 'dark' : 'light') + ';path=/;max-age=31536000;SameSite=Lax';
                sync();
            }

            // A página inteira troca de uma vez, com um esmaecer curto.
            function release() {
                requestAnimationFrame(function () {
                    requestAnimationFrame(function () { root.classList.remove('theme-instant'); });
                });
            }

            if (document.startViewTransition && ! reduced.matches) {
                document.startViewTransition(swap).finished.then(release, release);
            } else {
                swap();
                release();
            }
        });

        system.addEventListener('change', function () {
            if (! saved()) applyTheme();
        });

        var money = new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' });

        function countUp(element) {
            var target = parseFloat(element.dataset.count);
            if (isNaN(target) || element.dataset.counted) return;
            element.dataset.counted = '1';

            if (reduced.matches) {
                element.textContent = money.format(target);
                return;
            }

            var start = performance.now();
            var duration = 900;

            function frame(now) {
                var t = Math.min(1, (now - start) / duration);
                var eased = 1 - Math.pow(1 - t, 3);
                element.textContent = money.format(target * eased);
                if (t < 1) requestAnimationFrame(frame);
            }

            requestAnimationFrame(frame);
        }

        function reveal() {
            root.classList.add('reveal-ready');
            var items = document.querySelectorAll('.t-reveal:not(.is-visible)');

            if (! ('IntersectionObserver' in window)) {
                items.forEach(function (item) {
                    item.classList.add('is-visible');
                    item.querySelectorAll('[data-count]').forEach(countUp);
                });
                return;
            }

            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (! entry.isIntersecting) return;
                    entry.target.classList.add('is-visible');
                    entry.target.querySelectorAll('[data-count]').forEach(countUp);
                    observer.unobserve(entry.target);
                });
            }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });

            items.forEach(function (item) { observer.observe(item); });
        }

        function init() {
            applyTheme();
            reveal();
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init);
        } else {
            init();
        }

        document.addEventListener('livewire:navigated', init);

        // Ao navegar com wire:navigate, o Livewire troca os atributos do <html> pelos da
        // página nova, o que tirava o tema escuro por um instante. Corrigimos na hora,
        // antes de a tela ser pintada.
        function wantedDark() {
            if (document.body && document.body.hasAttribute('data-force-dark')) return true;
            var choice = saved();
            return choice ? choice === 'dark' : system.matches;
        }

        new MutationObserver(function () {
            var dark = wantedDark();
            if (root.classList.contains('dark') !== dark) root.classList.toggle('dark', dark);
            if (! root.classList.contains('js')) root.classList.add('js');
            if (! root.classList.contains('reveal-ready')) root.classList.add('reveal-ready');
        }).observe(root, { attributes: true, attributeFilter: ['class'] });

        document.addEventListener('livewire:navigating', function (event) {
            if (event.detail && typeof event.detail.onSwap === 'function') {
                event.detail.onSwap(function () { applyTheme(); });
            }
        });

        // Contagem dos números: elementos com data-countup="valor" contam do valor
        // anterior (ou zero) até o novo sempre que aparecem ou mudam.
        //   data-countup-format: money (centavos, padrão) | percent1 | percent0
        //   data-countup-plus: mostra "+" em valores positivos
        //   data-countup-prefix: texto fixo antes do número (ex.: "- ")
        var percent1 = new Intl.NumberFormat('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

        function formatCount(element, value) {
            var kind = element.dataset.countupFormat || 'money';
            var text = kind === 'percent1' ? percent1.format(value) + '%'
                : kind === 'percent0' ? Math.round(value) + '%'
                : kind === 'int' ? Math.round(value).toLocaleString('pt-BR')
                : money.format(value / 100);
            var plus = element.hasAttribute('data-countup-plus') && value > 0 ? '+' : '';
            return (element.dataset.countupPrefix || '') + plus + text;
        }

        function runCount(element) {
            var target = parseFloat(element.dataset.countup);
            if (isNaN(target) || element.dataset.countupDone === element.dataset.countup) return;

            var from = element.dataset.countupDone !== undefined ? parseFloat(element.dataset.countupDone) || 0 : 0;
            element.dataset.countupDone = element.dataset.countup;

            if (reduced.matches || from === target) {
                element.textContent = formatCount(element, target);
                return;
            }

            var start = performance.now();
            var duration = 900;
            var token = (element.__countToken || 0) + 1;
            element.__countToken = token;

            function frame(now) {
                if (element.__countToken !== token) return;
                var t = Math.min(1, (now - start) / duration);
                var eased = 1 - Math.pow(1 - t, 3);
                element.textContent = formatCount(element, from + (target - from) * eased);
                if (t < 1) requestAnimationFrame(frame);
            }

            requestAnimationFrame(frame);
        }

        function scanCounts(node) {
            if (! node || node.nodeType !== 1) return;
            if (node.hasAttribute('data-countup')) runCount(node);
            node.querySelectorAll('[data-countup]').forEach(runCount);
        }

        function startCounts() {
            scanCounts(document.body);
        }

        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                if (mutation.type === 'attributes') {
                    runCount(mutation.target);
                } else {
                    mutation.addedNodes.forEach(scanCounts);
                }
            });
        }).observe(document.documentElement, { subtree: true, childList: true, attributes: true, attributeFilter: ['data-countup'] });

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', startCounts);
        } else {
            startCounts();
        }
        document.addEventListener('livewire:navigated', startCounts);
    })();
</script>
