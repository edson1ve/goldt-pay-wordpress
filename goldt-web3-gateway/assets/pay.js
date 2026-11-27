// Pago MetaMask + verificación en cadena — Pasarela Web3 GOLDT (piloto testnet)
(function () {
  var msg = document.getElementById('g3-msg');
  var payBtn = document.getElementById('g3-pay-btn');
  var verifyBtn = document.getElementById('g3-verify-btn');
  function say(t, ok) { if (msg) { msg.textContent = t; msg.style.color = ok === true ? '#2fbf8f' : (ok === false ? '#e05d5d' : ''); } }

  // QR genérico (pago EIP-681 y enrolamiento 2FA): cualquier elemento con data-qr-uri
  document.querySelectorAll('[data-qr-uri]').forEach(function (el) {
    try {
      var qr = qrcode(0, 'M');
      qr.addData(el.getAttribute('data-qr-uri'));
      qr.make();
      el.innerHTML = qr.createSvgTag({ cellSize: 5, margin: 10, scalable: true });
    } catch (e) { /* el URI queda visible en texto como respaldo */ }
  });

  if (payBtn) payBtn.addEventListener('click', async function () {
    if (!window.ethereum) { say('MetaMask no está instalado en este navegador. Puedes transferir manualmente el monto exacto y pulsar «verificar».', false); return; }
    try {
      say('Conectando con MetaMask…');
      var provider = new ethers.BrowserProvider(window.ethereum);
      await provider.send('eth_requestAccounts', []);
      try { await provider.send('wallet_switchEthereumChain', [{ chainId: '0x61' }]); }
      catch (e) {
        if (e.code === 4902) await provider.send('wallet_addEthereumChain', [{ chainId: '0x61', chainName: 'BSC Testnet', nativeCurrency: { name: 'tBNB', symbol: 'tBNB', decimals: 18 }, rpcUrls: ['https://data-seed-prebsc-1-s1.binance.org:8545'], blockExplorerUrls: ['https://testnet.bscscan.com'] }]);
        else throw e;
      }
      var signer = await provider.getSigner();
      var token = new ethers.Contract(G3PAY.token, ['function transfer(address to, uint256 amount) returns (bool)'], signer);
      var amount = ethers.parseUnits(String(G3PAY.amount), Number(G3PAY.decimals));
      say('Confirma la transferencia en MetaMask…');
      var tx = await token.transfer(G3PAY.collector, amount);
      var input = document.getElementById('g3-txid'); if (input) input.value = tx.hash;
      say('Transacción enviada: ' + tx.hash + ' — esperando confirmación para verificar…');
      await tx.wait(1);
      say('Transacción confirmada en tu billetera. Verificando en el servidor…');
      setTimeout(function () { verify(false); }, 4000);
    } catch (e) { say('Pago cancelado o fallido: ' + (e.shortMessage || e.message || e), false); }
  });

  function verify(extra) {
    var body = new URLSearchParams({ action: 'g3_verify', nonce: G3PAY.nonce, order: G3PAY.order, key: G3PAY.key });
    var input = document.getElementById('g3-txid');
    if (input && input.value.trim()) body.set('txid', input.value.trim());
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
  if (verifyBtn) verifyBtn.addEventListener('click', function () { say('Consultando la cadena…'); verify(false); });
})();
