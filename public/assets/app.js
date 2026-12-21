// Shows details when hovering or tapping a history bar or a relative time.
const tip = document.getElementById('tip');

const show = (bar) => {
  tip.textContent = bar.dataset.tip;
  tip.hidden = false;
  const r = bar.getBoundingClientRect();
  const w = tip.offsetWidth;
  const left = Math.min(Math.max(8, r.left + r.width / 2 - w / 2), document.documentElement.clientWidth - w - 8);
  tip.style.left = `${left + window.scrollX}px`;
  tip.style.top = `${r.bottom + window.scrollY + 8}px`;
};
const hide = () => { tip.hidden = true; };
const hasTip = (el) => el.matches('[data-tip]');

document.addEventListener('pointerover', (e) => { if (e.pointerType === 'mouse' && hasTip(e.target)) show(e.target); });
document.addEventListener('pointerout', (e) => { if (e.pointerType === 'mouse' && hasTip(e.target)) hide(); });
document.addEventListener('click', (e) => { if (hasTip(e.target)) show(e.target); else hide(); });
document.addEventListener('focusin', (e) => { if (hasTip(e.target)) show(e.target); });
document.addEventListener('focusout', (e) => { if (hasTip(e.target)) hide(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hide(); });

// Updates the page in place every minute and when it comes back into view. A
// full reload would flicker (mostly on iPhones) and lose the scroll position.
const refresh = async () => {
  try {
    const res = await fetch(location.href, { cache: 'no-store' });
    if (!res.ok || res.redirected) {
      location.reload(); // e.g. signed out: show the login page
      return true;
    }
    const next = new DOMParser().parseFromString(await res.text(), 'text/html');
    hide();
    document.querySelector('main').replaceWith(next.querySelector('main'));
    document.title = next.title;
    document.querySelector('link[rel="icon"]').href = next.querySelector('link[rel="icon"]').href;
    return true;
  } catch {
    // Offline or server unreachable: keep the page, try again next time.
    return false;
  }
};
setInterval(refresh, 60000);
document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });

// Pull down to reload when opened from the home screen: there the browser has
// no pull-to-refresh of its own. In a normal tab the browser's is used.
if (matchMedia('(display-mode: standalone)').matches || navigator.standalone) {
  const pull = document.getElementById('pull');
  const icon = pull.firstElementChild;
  const threshold = 80;
  const sleep = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
  let startY = null;
  let dist = 0;
  let busy = false;
  const move = (y, extra = '') => { pull.style.transform = `translateY(${y}px) ${extra}`; };
  // Shrinks and fades out (transition in CSS), then resets.
  const collapse = async () => {
    move(0, 'scale(0.5)');
    pull.style.opacity = '0';
    await sleep(200);
    pull.hidden = true;
    pull.className = 'pull';
    pull.style.opacity = '';
    icon.style.transform = '';
  };
  document.addEventListener('touchstart', (e) => {
    startY = !busy && window.scrollY <= 0 ? e.touches[0].clientY : null;
    dist = 0;
  }, { passive: true });
  document.addEventListener('touchmove', (e) => {
    if (startY === null) return;
    dist = Math.max(0, e.touches[0].clientY - startY);
    pull.hidden = dist === 0;
    pull.classList.add('dragging');
    pull.classList.toggle('ready', dist >= threshold);
    move(Math.min(dist, threshold * 1.5) / 2);
    icon.style.transform = `rotate(${Math.min(dist / threshold, 1) * 180}deg)`;
  }, { passive: true });
  document.addEventListener('touchend', async () => {
    if (startY === null || pull.hidden) return;
    startY = null;
    pull.classList.remove('dragging');
    if (dist < threshold) {
      collapse();
      return;
    }
    // Rest in place and spin until the update is done, at least briefly so it
    // does not just blink.
    busy = true;
    move(threshold / 2);
    icon.style.transform = '';
    pull.classList.replace('ready', 'loading');
    const [ok] = await Promise.all([refresh(), sleep(500)]);
    pull.classList.remove('loading');
    if (!ok) {
      pull.classList.add('error');
      await sleep(800);
    }
    await collapse();
    busy = false;
  });
}

// Theme switch, cycles auto, light, dark. The cookie lets PHP render the chosen
// theme, so reloads do not flash.
const themeButton = document.getElementById('theme');
themeButton.addEventListener('click', () => {
  const themes = ['auto', 'light', 'dark'];
  const theme = themes[(themes.indexOf(document.documentElement.dataset.theme) + 1) % themes.length];
  document.documentElement.dataset.theme = theme;
  document.cookie = `theme=${theme}; max-age=31536000; secure; samesite=lax`;
  themeButton.setAttribute('aria-label', `Theme: ${theme}`);
  themeButton.title = `Theme: ${theme}`;
});
