// Pago por vías separadas + verificación en cadena — Pasarela Web3 GOLDT (piloto testnet)
(function () {
  var msg = document.getElementById('g3-msg');
  var payBtn = document.getElementById('g3-pay-btn');
  function say(t, ok) { if (msg) { msg.textContent = t; msg.style.color = ok === true ? '#2fbf8f' : (ok === false ? '#e05d5d' : ''); } }

  // Vías separadas: solo se ve el panel de la vía elegida.
  var routeRadios = document.querySelectorAll('input[name="g3_route"]');
  function showRoute(name) {
    document.querySelectorAll('.g3-panel').forEach(function (p) { p.hidden = p.getAttribute('data-route') !== name; });
  }
  routeRadios.forEach(function (r) { r.addEventListener('change', function () { showRoute(r.value); say(''); }); });
  if (routeRadios.length) showRoute(document.querySelector('input[name="g3_route"]:checked').value);

  function txidInputs() { return document.querySelectorAll('.g3-txid'); }
  function currentTxid() {
    var v = '';
    txidInputs().forEach(function (i) { if (i.value.trim()) v = i.value.trim(); });
    return v;
  }
  function setTxid(hash) { txidInputs().forEach(function (i) { i.value = hash; }); }

  // EIP-6963: preferir la billetera que el usuario anuncia (Web3 primero, Fase E)
  var announcedProviders = [];
  window.addEventListener('eip6963:announceProvider', function (e) { announcedProviders.push(e.detail.provider); });
  window.dispatchEvent(new Event('eip6963:requestProvider'));
  function ethProvider() { return announcedProviders[0] || window.ethereum; }

  // QR genérico (pago EIP-681 y enrolamiento 2FA): cualquier elemento con data-qr-uri
  document.querySelectorAll('[data-qr-uri]').forEach(function (el) {
    try {
      var qr = qrcode(0, 'M');
      qr.addData(el.getAttribute('data-qr-uri'));
      qr.make();
      el.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 10, scalable: true });
    } catch (e) { /* el URI queda visible en texto como respaldo */ }
  });

  async function payWith(provider) {
    var signer = await provider.getSigner();
    var token = new ethers.Contract(G3PAY.token, ['function transfer(address to, uint256 amount) returns (bool)'], signer);
    var amount = ethers.parseUnits(String(G3PAY.amount), Number(G3PAY.decimals));
    say('Confirma la transferencia en tu billetera…');
    var tx = await token.transfer(G3PAY.collector, amount);
    setTxid(tx.hash);
    say('Transacción enviada: ' + tx.hash + ' — esperando confirmación para verificar…');
    await tx.wait(1);
    say('Transacción confirmada en tu billetera. Verificando en el servidor…');
    setTimeout(function () { verify(false); }, 4000);
  }

  if (payBtn) payBtn.addEventListener('click', async function () {
    if (!ethProvider()) { say('No se detectó una billetera Web3 en este navegador. Puedes transferir manualmente el monto exacto y pulsar «verificar».', false); return; }
    try {
      say('Conectando con tu billetera…');
      var provider = new ethers.BrowserProvider(ethProvider());
      await provider.send('eth_requestAccounts', []);
      var addrEl = document.getElementById('g3-wallet-addr');
      if (addrEl) { var accts = await provider.send('eth_accounts', []); if (accts && accts[0]) addrEl.textContent = accts[0].slice(0, 6) + '…' + accts[0].slice(-4); }
      try { await provider.send('wallet_switchEthereumChain', [{ chainId: '0x61' }]); }
      catch (e) {
        if (e.code === 4902) await provider.send('wallet_addEthereumChain', [{ chainId: '0x61', chainName: 'BSC Testnet', nativeCurrency: { name: 'tBNB', symbol: 'tBNB', decimals: 18 }, rpcUrls: ['https://data-seed-prebsc-1-s1.binance.org:8545'], blockExplorerUrls: ['https://testnet.bscscan.com'] }]);
        else throw e;
      }
      await payWith(provider);
    } catch (e) { say('Pago cancelado o fallido: ' + (e.shortMessage || e.message || e), false); }
  });

  // WalletConnect (Fase B): QR de emparejamiento, firma en el teléfono y el hash vuelve solo.
  var wcBtn = document.getElementById('g3-wc-btn');
  if (wcBtn) wcBtn.addEventListener('click', async function () {
    try {
      var mod = window['@walletconnect/ethereum-provider'];
      var EP = mod && (mod.EthereumProvider || mod.default);
      if (!EP) { say('WalletConnect no cargó en esta página. Usa MetaMask o el QR EIP-681.', false); return; }
      say('Abriendo WalletConnect: escanea el código con tu billetera…');
      var wc = await EP.init({ projectId: G3PAY.wcProjectId, chains: [97], showQrModal: true, rpcMap: { 97: 'https://data-seed-prebsc-1-s1.binance.org:8545' }, metadata: { name: 'GOLDT Pay', description: 'Pago con tokens ISO_f — GOLDT Pay', url: location.origin, icons: [] } });
      await wc.enable();
      await payWith(new ethers.BrowserProvider(wc));
    } catch (e) { say('WalletConnect cancelado o fallido: ' + (e.message || e), false); }
  });

  function verify(extra) {
    var body = new URLSearchParams({ action: 'g3_verify', nonce: G3PAY.nonce, order: G3PAY.order, key: G3PAY.key });
    var txid = currentTxid();
    if (txid) body.set('txid', txid);
    if (extra) body.set('requote', '1');
    fetch(G3PAY.ajax, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.success) { say(j.data.msg, true); setTimeout(function () { location.reload(); }, 1500); }
        else {
          say(j.data.msg, false);
          if (j.data.requote && !document.getElementById('g3-requote-btn')) {
            var b = document.createElement('button');
            b.id = 'g3-requote-btn'; b.className = 'button'; b.textContent = 'Re-cotizar ahora';
            b.onclick = function () { verify(true); };
            msg.after(b);
          }
        }
      })
      .catch(function () { say('No se pudo contactar con el servidor de verificación.', false); });
  }
  document.querySelectorAll('.g3-verify-btn').forEach(function (b) { b.addEventListener('click', function () { say('Consultando la cadena…'); verify(false); }); });
})();
