window.UI = (() => {
  function toast(message, type = 'info') {
    const existing = document.querySelector('.toast');
    existing?.remove();

    const element = document.createElement('div');
    element.className = `toast toast-${type}`;
    element.textContent = message;
    element.setAttribute('role', type === 'danger' ? 'alert' : 'status');
    element.setAttribute('aria-live', type === 'danger' ? 'assertive' : 'polite');
    document.body.appendChild(element);

    window.setTimeout(() => element.remove(), 2800);
  }

  function loading(show = true) {
    const existing = document.querySelector('[data-loading-overlay]');
    if (!show) {
      existing?.remove();
      return;
    }

    if (existing) {
      return;
    }

    const overlay = document.createElement('div');
    overlay.className = 'loading-overlay';
    overlay.dataset.loadingOverlay = 'true';
    overlay.innerHTML = '<div class="spinner" role="status" aria-label="載入中"></div>';
    document.body.appendChild(overlay);
  }

  const activeMotion = new WeakMap();
  function motion(element, type) {
    if (!element || typeof element.animate !== 'function' ||
        window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const number = [
      { opacity: .8, transform: 'translateY(3px) scale(.985)' },
      { opacity: 1, transform: 'translateY(0) scale(1)' }
    ];
    const horizontal = direction => [
      { opacity: .72, transform: `translateX(${direction * 8}px)` },
      { opacity: 1, transform: 'translateX(0)' }
    ];
    const frames = type === 'month-back' ? horizontal(-1) :
                   type === 'month-next' ? horizontal(1) : number;
    activeMotion.get(element)?.cancel();
    activeMotion.set(element, element.animate(frames, {
      duration: type === 'number' ? 180 : 200,
      easing: 'cubic-bezier(.19,1,.22,1)'
    }));
  }

  async function confirm(message) {
    return window.confirm(message);
  }

  return { toast, loading, confirm, motion };
})();
