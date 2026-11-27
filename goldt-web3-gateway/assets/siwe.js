// Acceso y vinculación con billetera (SIWE) — GOLDT Pay (Fase E)
// La firma es un mensaje de verificación: sin gas, sin mover fondos, sin claves en el servidor.
(function () {
  async function connectSigner() {
    var announced = [];
    function onAnnounce(e) { announced.push(e.detail.provider); }
    window.addEventListener('eip6963:announceProvider', onAnnounce);
    window.dispatchEvent(new Event('eip6963:requestProvider'));
    await new Promise(function (r) { setTimeout(r, 350); });
    window.removeEventListener('eip6963:announceProvider', onAnnounce);
    var prov = announced[0] || window.ethereum;
    if (!prov) throw new Error('No se detectó ninguna billetera Web3 en este navegador.');
    var provider = new ethers.BrowserProvider(prov);
    await provider.send('eth_requestAccounts', []);
    return provider.getSigner();
  }
  async function pedirNonce(purpose) {
    var r = await fetch(G3SIWE.ajax, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: 'g3_siwe_nonce', purpose: purpose }) });
    var j = await r.json();
    if (!j.success) throw new Error((j.data && j.data.msg) || 'No se pudo pedir el desafío de firma.');
    return j.data;
  }
  async function run(purpose, action, msgEl, done) {
    try {
      msgEl.textContent = 'Conectando tu billetera…';
      var signer = await connectSigner();
      var d = await pedirNonce(purpose);
      msgEl.textContent = 'Firma el mensaje de verificación en tu billetera (sin gas)…';
      var sig = await signer.signMessage(d.message);
      var r = await fetch(G3SIWE.ajax, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams({ action: action, nonce: d.nonce, signature: sig }) });
      var j = await r.json();
      if (j.success) { msgEl.textContent = j.data.msg; if (done) done(j.data); }
      else msgEl.textContent = (j.data && j.data.msg) || 'No se pudo completar.';
    } catch (e) { msgEl.textContent = 'Cancelado o fallido: ' + (e.message || e); }
  }
  var linkBtn = document.getElementById('g3-link-btn');
  if (linkBtn) linkBtn.addEventListener('click', function () {
    run('link', 'g3_siwe_link', document.getElementById('g3-siwe-msg'), function () { setTimeout(function () { location.reload(); }, 1200); });
  });
  var loginBtn = document.getElementById('g3-siwe-login-btn');
  if (loginBtn) loginBtn.addEventListener('click', function () {
    run('login', 'g3_siwe_login', document.getElementById('g3-siwe-msg'), function (d) { location.href = d.redirect; });
  });
})();
