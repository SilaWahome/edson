(function () {
  const savedTheme = localStorage.getItem('norwell_theme') || 'dark';
  document.documentElement.classList.toggle('dark', savedTheme === 'dark');

  if (window.tailwind) {
    window.tailwind.config = Object.assign({}, window.tailwind.config || {}, { darkMode: 'class' });
  }

  function currentPage() {
    const p = (window.location.pathname.split('/').pop() || 'index.html').toLowerCase();
    return p || 'index.html';
  }

  function isActive(target) {
    const page = currentPage();
    if (target === 'growth') {
      return ['masterclasses.html', 'blog.html'].includes(page);
    }
    return page === target.toLowerCase();
  }

  function linkCls(active) {
    return active
      ? 'font-semibold text-zinc-950 dark:text-white underline underline-offset-4 transition'
      : 'hover:text-zinc-950 dark:hover:text-white transition';
  }

  window.syncThemeUi = function () {
    const isDark = document.documentElement.classList.contains('dark');
    const icon = document.getElementById('theme-toggle-icon');
    const label = document.getElementById('theme-toggle-label');
    if (icon) icon.className = isDark ? 'fas fa-sun text-[10px]' : 'fas fa-moon text-[10px]';
    if (label) label.textContent = isDark ? 'Light' : 'Dark';

    const logoWhite = document.getElementById('nav-logo-white');
    const logoDark = document.getElementById('nav-logo-dark');
    if (logoWhite) logoWhite.classList.toggle('hidden', !isDark);
    if (logoDark) logoDark.classList.toggle('hidden', isDark);
  };

  window.toggleSiteTheme = function () {
    const nextDark = !document.documentElement.classList.contains('dark');
    document.documentElement.classList.toggle('dark', nextDark);
    localStorage.setItem('norwell_theme', nextDark ? 'dark' : 'light');
    window.syncThemeUi();
  };

  window.toggleGrowthMenu = function (e) {
    if (e) e.stopPropagation();
    const dd = document.getElementById('nav-growth-dropdown');
    const btn = document.getElementById('nav-growth-trigger');
    if (!dd || !btn) return;
    const open = dd.classList.contains('hidden');
    dd.classList.toggle('hidden', !open);
    btn.setAttribute('aria-expanded', String(open));
  };

  window.closeGrowthMenu = function () {
    const dd = document.getElementById('nav-growth-dropdown');
    const btn = document.getElementById('nav-growth-trigger');
    if (dd) dd.classList.add('hidden');
    if (btn) btn.setAttribute('aria-expanded', 'false');
  };

  window.toggleMobileNav = function () {
    const drawer = document.getElementById('mobile-nav-drawer');
    if (drawer) drawer.classList.toggle('hidden');
  };

  function renderSharedNavbar() {
    const mount = document.getElementById('site-navbar');
    if (!mount) return;

    const extraTpl = document.getElementById('nav-extra-actions');
    const extraHtml = extraTpl ? extraTpl.innerHTML : '';

    mount.innerHTML = `
      <header id="main-navbar" class="sticky top-0 inset-x-0 z-40 bg-white/90 dark:bg-[#09090b]/90 backdrop-blur-md border-b border-zinc-200 dark:border-white/10 text-zinc-900 dark:text-white transition-colors duration-300">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-3">
          <a href="./index.html" class="flex items-center gap-2.5 group flex-shrink-0">
            <img id="nav-logo-white" src="./logo-white.png" alt="Edson Prucka Logo" class="h-8 w-auto object-contain hidden" />
            <img id="nav-logo-dark" src="./logo.png" alt="Edson Prucka Logo" class="h-8 w-auto object-contain" />
            <div class="flex flex-col">
              <span class="text-sm font-bold tracking-wider text-zinc-950 dark:text-white uppercase leading-tight">EDSON PRUCKA</span>
              <span class="text-[8px] font-medium tracking-[0.22em] text-zinc-500 dark:text-zinc-400 uppercase hidden sm:block">Speaker &bull; Entrepreneur &bull; Mentor</span>
            </div>
          </a>

          <nav id="nav-links" class="hidden lg:flex items-center gap-6 text-xs font-medium text-zinc-600 dark:text-zinc-300/90">
            <div class="relative group" id="nav-growth-menu">
              <button id="nav-growth-trigger" type="button" aria-expanded="false" aria-haspopup="true"
                onclick="toggleGrowthMenu(event)"
                class="inline-flex items-center gap-1.5 py-2 ${isActive('growth') ? 'font-semibold text-zinc-950 dark:text-white underline underline-offset-4' : 'font-semibold text-zinc-950 dark:text-white hover:opacity-80'} transition">
                <span>Growth Centre</span>
                <i class="fas fa-chevron-down text-[9px] opacity-70 transition-transform duration-200 group-hover:rotate-180"></i>
              </button>
              <div id="nav-growth-dropdown" class="hidden group-hover:block absolute left-0 top-full pt-1.5 w-52 z-50">
                <div class="rounded-xl bg-white dark:bg-[#111113] border border-zinc-200 dark:border-zinc-800 shadow-xl py-1.5 backdrop-blur-md">
                  <a href="./index.html#mentorship" onclick="closeGrowthMenu()" class="block px-4 py-2 text-xs text-zinc-700 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:text-white dark:hover:bg-white/5 transition">Mentorship</a>
                  <a href="./masterclasses.html" onclick="closeGrowthMenu()" class="block px-4 py-2 text-xs text-zinc-700 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:text-white dark:hover:bg-white/5 transition">Masterclasses</a>
                  <a href="./blog.html" onclick="closeGrowthMenu()" class="block px-4 py-2 text-xs text-zinc-700 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:text-white dark:hover:bg-white/5 transition">Blog</a>
                  <a href="./testimonials.html" onclick="closeGrowthMenu()" class="block px-4 py-2 text-xs text-zinc-700 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:text-white dark:hover:bg-white/5 transition">Testimonials</a>
                  <a href="./hall-of-excellence.html" onclick="closeGrowthMenu()" class="block px-4 py-2 text-xs text-zinc-700 hover:text-zinc-950 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:text-white dark:hover:bg-white/5 transition">Hall of Excellence</a>
                </div>
              </div>
            </div>
            <a href="./about.html" class="${linkCls(isActive('about.html'))}">About Me</a>
            <a href="./shop.html" class="${linkCls(isActive('shop.html'))}">Wellness Shop</a>
            <a href="./clinic.html" class="${linkCls(isActive('clinic.html'))}">Wellness Clinic</a>
            <a href="./index.html#global" class="hover:text-zinc-950 dark:hover:text-white transition">Chapters</a>
            <a href="./gallery.html" class="${linkCls(isActive('gallery.html'))}">Gallery</a>
            <a href="./contact.html" class="${linkCls(isActive('contact.html'))}">Contact</a>
          </nav>

          <div class="flex items-center gap-2">
            ${extraHtml}
            <button id="theme-toggle-btn" type="button" onclick="toggleSiteTheme()" aria-label="Toggle Light and Dark Mode"
              class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-[11px] font-medium border border-zinc-300 text-zinc-700 hover:border-zinc-900 dark:border-white/15 dark:text-zinc-300 dark:hover:border-white/40 transition">
              <i id="theme-toggle-icon" class="fas fa-sun text-[10px]"></i>
              <span id="theme-toggle-label" class="hidden sm:inline">Light</span>
            </button>
            <a href="./login.html"
              class="inline-flex items-center gap-1.5 px-4 py-1.5 rounded-full bg-zinc-950 text-white hover:bg-zinc-800 dark:bg-white/10 dark:hover:bg-white/20 border border-zinc-950 dark:border-white/15 text-[11px] font-semibold tracking-wide transition">
              <span>Login</span>
            </a>
            <button type="button" onclick="toggleMobileNav()" aria-label="Open menu"
              class="lg:hidden inline-flex items-center justify-center w-9 h-9 rounded-full border border-zinc-300 dark:border-white/15 text-zinc-700 dark:text-zinc-200">
              <i class="fas fa-bars text-xs"></i>
            </button>
          </div>
        </div>

        <div id="mobile-nav-drawer" class="hidden lg:hidden border-t border-zinc-200 dark:border-zinc-800 bg-white dark:bg-[#09090b] px-4 py-4 space-y-2 text-xs font-medium">
          <p class="text-[10px] font-bold uppercase tracking-widest text-zinc-400 px-2 pt-1">Growth Centre</p>
          <a href="./index.html#mentorship" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Mentorship</a>
          <a href="./masterclasses.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Masterclasses</a>
          <a href="./blog.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Blog</a>
          <a href="./testimonials.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Testimonials</a>
          <a href="./hall-of-excellence.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Hall of Excellence</a>
          <div class="border-t border-zinc-200 dark:border-zinc-800 my-2"></div>
          <a href="./about.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">About Me</a>
          <a href="./shop.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Wellness Shop</a>
          <a href="./clinic.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Wellness Clinic</a>
          <a href="./index.html#global" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Chapters</a>
          <a href="./gallery.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Gallery</a>
          <a href="./contact.html" class="block px-2 py-1.5 rounded-lg hover:bg-zinc-100 dark:hover:bg-white/5">Contact</a>
        </div>
      </header>
    `;

    window.syncThemeUi();

    if (!document.getElementById('scroll-progress-rail')) {
      const rail = document.createElement('div');
      rail.id = 'scroll-progress-rail';
      rail.setAttribute('aria-hidden', 'true');
      rail.className = 'fixed right-2 sm:right-3.5 top-20 bottom-6 w-[3px] rounded-full bg-zinc-300/60 dark:bg-white/10 z-40 pointer-events-none';
      rail.innerHTML = '<div id="scroll-progress-fill" class="relative w-full h-0 rounded-full bg-zinc-950 dark:bg-white transition-[height] duration-75 ease-out"><span class="absolute -bottom-1.5 left-1/2 -translate-x-1/2 w-2.5 h-2.5 rounded-full bg-zinc-950 dark:bg-white shadow-[0_0_10px_rgba(0,0,0,0.35)] dark:shadow-[0_0_10px_rgba(255,255,255,0.65)]"></span></div>';
      document.body.appendChild(rail);

      let ticking = false;
      function updateScrollRail() {
        const fill = document.getElementById('scroll-progress-fill');
        if (!fill) return;
        const docH = Math.max(document.documentElement.scrollHeight - window.innerHeight, 1);
        const y = window.scrollY || window.pageYOffset || 0;
        fill.style.height = Math.min(Math.max((y / docH) * 100, 0), 100).toFixed(2) + '%';
      }
      window.addEventListener('scroll', () => {
        if (!ticking) {
          requestAnimationFrame(() => { updateScrollRail(); ticking = false; });
          ticking = true;
        }
      }, { passive: true });
      updateScrollRail();
    }
  }

  document.addEventListener('click', (e) => {
    const wrap = document.getElementById('nav-growth-menu');
    if (wrap && !wrap.contains(e.target)) window.closeGrowthMenu();
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') window.closeGrowthMenu();
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', renderSharedNavbar);
  } else {
    renderSharedNavbar();
  }
})();
