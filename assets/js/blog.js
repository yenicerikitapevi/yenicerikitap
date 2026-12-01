/* Blog yazı sayfası: okuma çubuğu, içindekilerde okunan başlığı vurgulama, bağlantı kopyalama */
(function () {
  var article = document.querySelector('.blog-wrap .bl-content');

  var bar = document.querySelector('.blog-wrap .bl-progress');
  if (bar && article) {
    var onScroll = function () {
      var r = article.getBoundingClientRect();
      var total = Math.max(article.offsetHeight - window.innerHeight * 0.6, 1);
      var done = Math.min(Math.max(-r.top, 0), total);
      bar.style.width = (done / total * 100) + '%';
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  var links = document.querySelectorAll('.blog-wrap .bl-side .bl-toc a');
  if (links.length && 'IntersectionObserver' in window) {
    var map = {};
    links.forEach(function (a) { map[a.getAttribute('href').slice(1)] = a; });
    var io = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.isIntersecting && map[en.target.id]) {
          links.forEach(function (a) { a.classList.remove('on'); });
          map[en.target.id].classList.add('on');
        }
      });
    }, { rootMargin: '0px 0px -70% 0px' });
    Object.keys(map).forEach(function (id) {
      var h = document.getElementById(id);
      if (h) io.observe(h);
    });
  }

  document.querySelectorAll('.blog-wrap .bl-toc-mobile a').forEach(function (a) {
    a.addEventListener('click', function () { a.closest('details').removeAttribute('open'); });
  });

  document.querySelectorAll('.blog-wrap [data-bl-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var url = btn.getAttribute('data-bl-copy');
      var label = btn.querySelector('span');
      var done = function () {
        if (!label) return;
        var old = label.textContent;
        label.textContent = 'Kopyalandı';
        setTimeout(function () { label.textContent = old; }, 1800);
      };
      if (navigator.clipboard) {
        navigator.clipboard.writeText(url).then(done, function () { window.prompt('Linki kopyalayın:', url); });
      } else {
        window.prompt('Linki kopyalayın:', url);
      }
    });
  });
})();
