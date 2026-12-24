'use strict';
window.portalFactor = (() => {
  function panel(title, description, options = {}) {
    const required = Boolean(options.required);
    const dialog = document.createElement('dialog');
    dialog.setAttribute('aria-labelledby','factorHeading');
    dialog.style.cssText = 'position:fixed;inset:0;width:100vw;max-width:none;height:100dvh;max-height:none;margin:0;padding:24px;border:0;color:#173043;background:linear-gradient(160deg,#f0f9f7 0%,#eef4ff 100%);display:flex;align-items:center;justify-content:center;overflow:auto;box-sizing:border-box';
    dialog.innerHTML = `<form style="width:min(440px,100%);background:#fff;border-radius:20px;padding:28px 24px;box-shadow:0 20px 60px rgba(9,43,82,.16);border:1px solid #dbe7ee;display:grid;gap:14px;box-sizing:border-box">
      <div style="display:flex;align-items:center;gap:10px;font-weight:800;font-size:15px;color:#0f766e">
        <img src="bill/logo.png" alt="" width="28" height="28" style="border-radius:7px">
        <span>BillCraft Pro · 2FA Security</span>
      </div>
      <h2 id="factorHeading" style="font-size:22px;margin:0;color:#0f293a"></h2>
      <p style="font-size:14px;margin:0;color:#415b6d;line-height:1.5"></p>
      <div class="field" data-fields style="display:grid;gap:10px"></div>
      <div role="alert" style="color:#ad2130;font-size:13px;font-weight:600"></div>
      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <button class="btn primary" type="submit" style="flex:1">Verify</button>
        <button class="btn" type="button" style="color:#173043">Cancel</button>
      </div></form>`;
    dialog.querySelector('h2').textContent = title;
    dialog.querySelector('p').textContent = description;
    const fields = dialog.querySelector('[data-fields]');
    const cancel = dialog.querySelector('[type=button]');
    const submit = dialog.querySelector('[type=submit]');
    const error = dialog.querySelector('[role=alert]');
    if (required) cancel.hidden = true;
    cancel.onclick = () => { if (!required) dialog.close(); };
    dialog.onkeydown = e => e.stopPropagation();
    dialog.oncancel = e => { if (required || submit.disabled) e.preventDefault(); };
    dialog.onclose = () => dialog.remove();
    document.body.append(dialog);
    function input(label, password = false) {
      const field = document.createElement('input');
      const caption = document.createElement('label');
      caption.textContent = label;
      caption.style.cssText = 'font-size:13px;font-weight:700;color:#173043';
      field.type = password ? 'password' : 'text';
      field.autocomplete = password ? 'current-password' : 'one-time-code';
      field.required = true;
      field.maxLength = password ? 1024 : 32;
      field.style.cssText = 'display:block;width:100%;box-sizing:border-box;margin-top:6px;color:#173043;background:white;border:1px solid #90a5b5;padding:12px;border-radius:10px;font-size:15px';
      caption.append(field);
      fields.append(caption);
      return field;
    }
    function onSubmit(handler) {
      dialog.querySelector('form').onsubmit = async e => {
        e.preventDefault();
        if (submit.disabled) return;
        submit.disabled = cancel.disabled = true;
        error.textContent = '';
        try { await handler(); }
        catch (err) { error.textContent = err.message; }
        finally { submit.disabled = cancel.disabled = false; }
      };
    }
    return {dialog, fields, submit, cancel, input, onSubmit};
  }

  const codeLabel = '6-digit code or unused recovery code';
  function login() {
    return new Promise(resolve => {
      const view = panel('Two-step verification','Enter the 6-digit PIN from Google Authenticator (billcraft_pro). If your phone is unavailable, use an unused recovery code.');
      const code = view.input(codeLabel);
      code.inputMode = 'numeric';
      view.submit.textContent = 'Verify & Sign in';
      view.cancel.textContent = 'Back to Login';
      view.onSubmit(() => view.dialog.close(code.value.trim()));
      view.dialog.addEventListener('close', () => resolve(view.dialog.returnValue));
      view.dialog.showModal();
      code.focus();
    });
  }

  function backup(codes, onDone) {
    const view = panel('2FA is now ON','Save these one-time recovery codes in a safe place. They are shown only once. Use one in place of an Authenticator code if you lose your phone.');
    const list = document.createElement('pre');
    list.style.cssText = 'font-size:14px;line-height:1.8;text-align:center;user-select:all;overflow:auto;background:#f4f8fb;padding:12px;border-radius:10px;margin:0';
    list.textContent = codes.join('\n');
    view.fields.append(list);
    view.cancel.textContent = 'Done';
    view.submit.textContent = 'Download codes';
    view.dialog.addEventListener('close', () => { if (typeof onDone === 'function') onDone(); }, { once: true });
    view.onSubmit(() => {
      const link = document.createElement('a');
      link.href = URL.createObjectURL(new Blob([list.textContent], {type:'text/plain'}));
      link.download = 'BillCraft-recovery-codes.txt';
      link.click();
      setTimeout(() => URL.revokeObjectURL(link.href), 10000);
    });
    view.dialog.showModal();
  }

  async function manage({admin = false, required = false, passwordLabel = '', pinOnly = false, call: adapter, onChanged} = {}) {
    const call = adapter || ( (operation,password,factorCode) => portalApi('portal_2fa',{operation,password,factorCode}));
    let enabled;
    try { ({enabled} = await call('status')); }
    catch (error) { if (admin) alert(error.message); else setBanner(error.message,'error'); return; }
    const heading = required && !enabled
      ? '2FA Setup Required'
      : 'Google Authenticator · ' + (enabled ? 'On' : 'Off');
    const confirmTarget = pinOnly ? '6-digit workspace PIN' : 'password';
    const desc = enabled
      ? `Turning off 2FA also invalidates your recovery codes. Enter your ${confirmTarget} and a fresh code to confirm.`
      : (required
        ? `Your 30-day grace period has ended. Confirm your ${confirmTarget} and set up Google Authenticator (billcraft_pro) to continue using your account.`
        : `Confirm your ${confirmTarget} to set up two-step verification.`);
    const view = panel(heading, desc, { required: required && !enabled });
    const password = view.input(passwordLabel || (admin ? 'Admin password' : 'Portal password'),true);
    if (pinOnly) {
      password.inputMode = 'numeric';
      password.maxLength = 6;
      password.pattern = '[0-9]{6}';
      password.placeholder = 'Enter 6-digit workspace PIN';
      password.autocomplete = 'off';
    }
    let code = enabled ? view.input(codeLabel) : null;
    view.submit.textContent = enabled ? 'Turn off 2FA' : 'Set up 2FA';
    view.onSubmit(async () => {
      if (!code) {
        const {email,secret} = await call('start',password.value);
        const issuer = 'billcraft_pro';
        const accountEmail = String(email || '').trim() || (admin ? 'admin' : 'user');
        const cleanSecret = String(secret || '').replace(/\s+/g,'').toUpperCase();
        const encodedIssuer = encodeURIComponent(issuer);
        const uri = 'otpauth://totp/' + encodedIssuer + ':' + encodeURIComponent(accountEmail) +
          '?secret=' + encodeURIComponent(cleanSecret) + '&issuer=' + encodedIssuer +
          '&algorithm=SHA1&digits=6&period=30';
        const hint = document.createElement('p');
        hint.textContent = 'Scan in Google Authenticator (billcraft_pro · ' + accountEmail + ') or enter this setup key within 10 minutes.';
        const key = document.createElement('code');
        key.textContent = cleanSecret;
        key.style.cssText = 'display:block;text-align:center;font-weight:700;letter-spacing:1px;overflow-wrap:anywhere;user-select:all;padding:8px;border-radius:8px;background:#f1f5f9';
        view.fields.append(hint);
        if (window.BillCraftQRCode) {
          const image = new Image();
          image.alt = 'Authenticator setup QR';
          image.style.cssText = 'display:block;width:240px;height:240px;max-width:100%;margin:auto;background:#fff;border-radius:6px;image-rendering:pixelated';
          image.src = window.BillCraftQRCode.toDataURL(uri,360);
          view.fields.append(image);
        }
        const openLink = document.createElement('a');
        openLink.href = uri;
        openLink.className = 'btn sm';
        openLink.style.cssText = 'text-align:center;justify-content:center;text-decoration:none';
        openLink.textContent = 'Open in Google Authenticator';
        view.fields.append(openLink, key);
        code = view.input('6-digit Authenticator code');
        code.inputMode = 'numeric';
        code.pattern = '[0-9]{6}';
        view.submit.textContent = 'Enable 2FA';
        code.focus();
        return;
      }
      const result = await call(enabled ? 'disable' : 'enable',password.value,code.value.trim());
      view.dialog.close();
      if (!enabled) backup(result.codes, () => { if (typeof onChanged === 'function') onChanged(true); });
      else {
        if (!admin) showToast('2FA turned off');
        if (typeof onChanged === 'function') onChanged(false);
      }
    });
    view.dialog.showModal();
  }
  return {login,manage};
})();