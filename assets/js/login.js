document.addEventListener('DOMContentLoaded', () => {
  const form = document.querySelector('#login-form');
  const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
  if (!form) {
    const forgot = document.querySelector('#forgot-form');
    const reset = document.querySelector('#reset-form');
    const notice = document.querySelector('#reset-notice');
    const active = forgot || reset;
    if (!active || !notice) return;
    // Read the secret from the fragment, then remove it from browser history.
    const secret = reset ? location.hash.slice(1).match(/^([1-9][0-9]{0,9})\.([a-f0-9]{64})$/) : null;
    if (reset && location.hash) history.replaceState(null, '', location.pathname + location.search);
    const button = active.querySelector('button[type="submit"]');
    if (reset && !secret) {
      notice.textContent = '重設連結無效或已失效，請重新申請。';
      button.disabled = true;
      return;
    }
    active.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (button.disabled) return;
      const fields = new FormData(active);
      button.disabled = true;
      notice.textContent = '';
      try {
        if (forgot) {
          await Api.post('/api/auth.php?action=forgot_password', {
            email: fields.get('email'), csrf_token: token
          });
          notice.textContent = '若此信箱已註冊且帳號可使用，系統將寄出重設密碼連結。請查看收件匣及垃圾郵件，60 秒後可再申請。';
          window.setTimeout(() => { button.disabled = false; }, 60000);
          return;
        }
        if (fields.get('password') !== fields.get('confirm_password')) {
          throw new Error('兩次新密碼不一致。');
        }
        await Api.post('/api/auth.php?action=reset_password', {
          id: secret[1], token: secret[2], password: fields.get('password'),
          confirm_password: fields.get('confirm_password'), csrf_token: token
        });
        try { localStorage.removeItem('workday.login.password'); } catch (_) {}
        notice.textContent = '密碼已更新，請使用新密碼登入。';
        active.reset();
        window.setTimeout(() => { location.href = '/login.php'; }, 1800);
        return;
      } catch (error) {
        notice.textContent = error.message || '操作失敗，請稍後再試。';
        button.disabled = false;
      }
    });
    return;
  }
  const identifierInput = document.querySelector('#identifier');
  const passwordInput = document.querySelector('#password');
  const rememberAccount = document.querySelector('#remember-account');
  const rememberPassword = document.querySelector('#remember-password');
  const accountKey = 'workday.login.identifier';
  const passwordKey = 'workday.login.password';

  const savedIdentifier = localStorage.getItem(accountKey);
  const savedPassword = localStorage.getItem(passwordKey);

  if (savedIdentifier) {
    identifierInput.value = savedIdentifier;
    rememberAccount.checked = true;
  }

  if (savedPassword) {
    passwordInput.value = savedPassword;
    rememberPassword.checked = true;
    rememberAccount.checked = true;
  }

  rememberPassword?.addEventListener('change', () => {
    if (rememberPassword.checked) {
      rememberAccount.checked = true;
    } else {
      localStorage.removeItem(passwordKey);
    }
  });

  rememberAccount?.addEventListener('change', () => {
    if (!rememberAccount.checked) {
      rememberPassword.checked = false;
      localStorage.removeItem(accountKey);
      localStorage.removeItem(passwordKey);
    }
  });

  function saveRememberedLogin(formData) {
    if (rememberAccount.checked || rememberPassword.checked) {
      localStorage.setItem(accountKey, String(formData.get('identifier') || ''));
    } else {
      localStorage.removeItem(accountKey);
    }

    if (rememberPassword.checked) {
      localStorage.setItem(passwordKey, String(formData.get('password') || ''));
    } else {
      localStorage.removeItem(passwordKey);
    }
  }

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();

    const submitButton = form.querySelector('button[type="submit"]');
    const formData = new FormData(form);

    submitButton.disabled = true;
    UI.loading(true);

    try {
      const data = await Api.post('/api/auth.php?action=login', {
        identifier: formData.get('identifier'),
        password: formData.get('password'),
        csrf_token: token,
      });

      saveRememberedLogin(formData);
      UI.toast('\u767b\u5165\u6210\u529f', 'success');
      window.location.href = data.redirect || '/work-log.php';
    } catch (error) {
      UI.toast(error.message || '\u767b\u5165\u5931\u6557', 'danger');
    } finally {
      submitButton.disabled = false;
      UI.loading(false);
    }
  });
});
