{{--
  Tema das páginas públicas. Roda antes do CSS para não piscar:
  usa a escolha salva (claro/escuro) ou, se não houver, a do sistema.
--}}
<script>
    (function () {
        var root = document.documentElement;
        var saved = null;
        root.classList.add('js');
        try { saved = localStorage.getItem('educadin.theme'); } catch (e) {}
        var dark = saved ? saved === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
        root.classList.toggle('dark', dark);
        // Guarda também em cookie, para o servidor já mandar a página no tema certo.
        document.cookie = 'educadin_theme=' + (dark ? 'dark' : 'light') + ';path=/;max-age=31536000;SameSite=Lax';
        // Se o script que revela as seções não rodar (erro, bloqueio), mostra tudo mesmo assim.
        setTimeout(function () {
            if (! root.classList.contains('reveal-ready')) root.classList.add('reveal-off');
        }, 2500);
    })();
</script>
