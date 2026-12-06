const express = require('express');
const path = require('path');
const fs = require('fs');
const pino = require('pino');
const QRCode = require('qrcode');
const {
  default: makeWASocket,
  useMultiFileAuthState,
  DisconnectReason,
  fetchLatestWaWebVersion,
  fetchLatestBaileysVersion,
  Browsers
} = require('@whiskeysockets/baileys');

const PORT = Number(process.env.WA_BOT_PORT || 3001);
const HOST = process.env.WA_BOT_HOST || '127.0.0.1';
const SECRET = process.env.WA_BOT_SECRET || '';
const API_URL = process.env.WA_API_URL || 'https://edsonprucka.com/api.php';
const AUTH_DIR = path.join(__dirname, 'auth_info');

const app = express();
app.use(express.json({ limit: '1mb' }));

if (SECRET) {
  app.use((req, res, next) => {
    if (req.headers['x-wa-secret'] !== SECRET) {
      return res.status(401).json({ status: 'error', message: 'Unauthorized bot request' });
    }
    next();
  });
}

let sock = null;
let connState = 'disconnected'; // disconnected | connecting | qr_ready | open
let qrRaw = null;
let qrDataUrl = null;
let lastError = null;
let reconnectTimer = null;
let isStarting = false;

function normalizeJid(input) {
  const raw = String(input || '').trim();
  if (!raw) return '';
  if (raw.endsWith('@g.us') || raw.endsWith('@s.whatsapp.net')) return raw;
  let digits = raw.replace(/[^\d]/g, '');
  if (!digits) return '';
  if (digits.startsWith('0') && digits.length === 10) {
    digits = '256' + digits.slice(1);
  }
  return `${digits}@s.whatsapp.net`;
}

async function startSocket() {
  if (isStarting) return;
  isStarting = true;
  if (reconnectTimer) {
    clearTimeout(reconnectTimer);
    reconnectTimer = null;
  }
  connState = 'connecting';
  lastError = null;

  try {
    if (sock) {
      try { sock.ev.removeAllListeners(); sock.end(); } catch {}
      sock = null;
    }
    if (!fs.existsSync(AUTH_DIR)) fs.mkdirSync(AUTH_DIR, { recursive: true });
    const { state, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
    let version;
    try {
      const latest = typeof fetchLatestWaWebVersion === 'function'
        ? await fetchLatestWaWebVersion({})
        : await fetchLatestBaileysVersion();
      if (latest?.version) {
        version = latest.version;
        console.log('[Norwell WA Bot] Using live WA Web version:', version);
      }
    } catch (e) {
      try {
        const fb = await fetchLatestBaileysVersion();
        version = fb?.version;
        console.log('[Norwell WA Bot] Fallback Baileys version:', version);
      } catch (e2) {
        version = undefined;
        console.warn('[Norwell WA Bot] Version fetch failed:', e2.message);
      }
    }

    sock = makeWASocket({
      ...(version ? { version } : {}),
      auth: state,
      logger: pino({ level: 'silent' }),
      browser: Browsers.ubuntu('Chrome'),
      syncFullHistory: false,
      markOnlineOnConnect: false,
      connectTimeoutMs: 60000
    });

    sock.ev.on('creds.update', saveCreds);

    sock.ev.on('messages.upsert', async ({ messages, type }) => {
      if (type !== 'notify' || !Array.isArray(messages)) return;
      for (const m of messages) {
        try {
          if (!m?.message || m.key?.fromMe) continue;
          const remoteJid = m.key?.remoteJid || '';
          if (!remoteJid.endsWith('@g.us')) continue;
          const text = (
            m.message.conversation ||
            m.message.extendedTextMessage?.text ||
            m.message.imageMessage?.caption ||
            ''
          ).trim();
          if (!text) continue;
          const cmd = text.toLowerCase().split(/\s+/)[0].replace(/[^a-z]/g, '');
          const triggers = ['hi', 'hello', 'hey', 'help', 'menu', 'guide', 'norwell', 'docs', 'doc', 'documentation', 'manual', 'howto', 'how', 'financials', 'financial', 'attendance', 'logs', 'log', 'stock', 'products', 'addstock', 'stockin', 'stockout', 'bills', 'masterclasses', 'masterclass', 'cob'];
          if (!triggers.includes(cmd)) continue;

          const headers = { 'Content-Type': 'application/json' };
          if (SECRET) headers['X-WA-Secret'] = SECRET;
          const resp = await fetch(`${API_URL}?action=wa_incoming_trigger`, {
            method: 'POST',
            headers,
            body: JSON.stringify({
              group_jid: remoteJid,
              sender_jid: m.key?.participant || '',
              text
            })
          });
          const data = await resp.json().catch(() => null);
          if (data?.status === 'success' && data?.reply) {
            await sock.sendMessage(remoteJid, { text: data.reply });
          }
        } catch (err) {
          console.error('[Norwell WA Bot] Trigger error:', err.message);
        }
      }
    });

    sock.ev.on('connection.update', async (update) => {
      const { connection, lastDisconnect, qr } = update;
      if (qr) {
        qrRaw = qr;
        connState = 'qr_ready';
        console.log('[Norwell WA Bot] QR code generated and ready to scan!');
        try {
          qrDataUrl = await QRCode.toDataURL(qr, { width: 280, margin: 2 });
        } catch {
          qrDataUrl = null;
        }
      }
      if (connection === 'open') {
        connState = 'open';
        qrRaw = null;
        qrDataUrl = null;
        lastError = null;
        console.log('[Norwell WA Bot] Connected to WhatsApp:', sock?.user?.id || '');
      } else if (connection === 'close') {
        const statusCode = lastDisconnect?.error?.output?.statusCode;
        const errMsg = lastDisconnect?.error?.message || 'Connection closed';
        console.error(`[Norwell WA Bot] Connection closed (code=${statusCode}, msg=${errMsg})`);
        const loggedOut = statusCode === DisconnectReason.loggedOut || statusCode === 401 || statusCode === 405;
        connState = 'disconnected';
        if (loggedOut) {
          lastError = `WhatsApp rejected session (code ${statusCode || 'unknown'}: ${errMsg}). Cleared auth; retrying fresh QR...`;
          qrRaw = null;
          qrDataUrl = null;
          try { if (fs.existsSync(AUTH_DIR)) fs.rmSync(AUTH_DIR, { recursive: true, force: true }); } catch {}
          reconnectTimer = setTimeout(() => startSocket(), 8000);
        } else {
          lastError = `${errMsg} (code ${statusCode || 'net'}), reconnecting...`;
          reconnectTimer = setTimeout(() => startSocket(), 5000);
        }
      }
    });
  } catch (err) {
    connState = 'disconnected';
    lastError = err.message || 'Failed to start Baileys socket';
    console.error('[Norwell WA Bot] startSocket error:', lastError);
    reconnectTimer = setTimeout(() => startSocket(), 8000);
  } finally {
    isStarting = false;
  }
}

app.get('/status', (req, res) => {
  res.json({
    status: 'success',
    connected: connState === 'open',
    state: connState,
    qr_data_url: qrDataUrl,
    qr_raw: qrRaw,
    me: sock?.user || null,
    last_error: lastError
  });
});

app.post('/connect', async (req, res) => {
  if (connState === 'open') {
    return res.json({ status: 'success', connected: true, state: 'open', me: sock?.user || null });
  }
  await startSocket();
  res.json({ status: 'success', connected: connState === 'open', state: connState });
});

app.post('/logout', async (req, res) => {
  try {
    if (sock) {
      await sock.logout().catch(() => {});
      sock = null;
    }
    if (fs.existsSync(AUTH_DIR)) {
      fs.rmSync(AUTH_DIR, { recursive: true, force: true });
    }
    connState = 'disconnected';
    qrRaw = null;
    qrDataUrl = null;
    await startSocket();
    res.json({ status: 'success', message: 'Logged out. Ready for new QR scan.' });
  } catch (err) {
    res.status(500).json({ status: 'error', message: err.message });
  }
});

app.post('/groups/create', async (req, res) => {
  if (!sock || connState !== 'open') {
    return res.status(409).json({ status: 'error', message: 'WhatsApp is not connected. Scan QR first.' });
  }
  const name = String(req.body?.name || 'Norwell').trim() || 'Norwell';
  const rawList = Array.isArray(req.body?.participants) ? req.body.participants : [];
  const jids = [...new Set(rawList.map(normalizeJid).filter(Boolean))];
  if (jids.length === 0) {
    return res.status(422).json({ status: 'error', message: 'Provide at least one valid phone number to create the group.' });
  }
  try {
    const group = await sock.groupCreate(name, jids);
    res.json({
      status: 'success',
      group_jid: group.id,
      subject: group.subject || name,
      participants: jids
    });
  } catch (err) {
    res.status(500).json({ status: 'error', message: err.message || 'Failed to create WhatsApp group.' });
  }
});

app.post('/groups/add', async (req, res) => {
  if (!sock || connState !== 'open') {
    return res.status(409).json({ status: 'error', message: 'WhatsApp is not connected. Scan QR first.' });
  }
  const groupJid = String(req.body?.group_jid || '').trim();
  const rawList = Array.isArray(req.body?.participants) ? req.body.participants : [];
  const jids = [...new Set(rawList.map(normalizeJid).filter(Boolean))];
  if (!groupJid.endsWith('@g.us') || jids.length === 0) {
    return res.status(422).json({ status: 'error', message: 'Valid group_jid and at least one phone number are required.' });
  }
  try {
    const result = await sock.groupParticipantsUpdate(groupJid, jids, 'add');
    res.json({ status: 'success', group_jid: groupJid, added: jids, result });
  } catch (err) {
    res.status(500).json({ status: 'error', message: err.message || 'Failed to add participant(s).' });
  }
});

app.get('/groups/:jid', async (req, res) => {
  if (!sock || connState !== 'open') {
    return res.status(409).json({ status: 'error', message: 'WhatsApp is not connected.' });
  }
  try {
    const meta = await sock.groupMetadata(req.params.jid);
    res.json({
      status: 'success',
      group_jid: meta.id,
      subject: meta.subject,
      participants: (meta.participants || []).map(p => ({ id: p.id, admin: p.admin || null }))
    });
  } catch (err) {
    res.status(500).json({ status: 'error', message: err.message });
  }
});

app.post('/send', async (req, res) => {
  if (!sock || connState !== 'open') {
    return res.status(409).json({ status: 'error', message: 'WhatsApp is not connected. Scan QR first.' });
  }
  const to = normalizeJid(req.body?.to || '');
  const message = String(req.body?.message || '').trim();
  if (!to || !message) {
    return res.status(422).json({ status: 'error', message: 'Recipient (to) and message text are required.' });
  }
  try {
    const sent = await sock.sendMessage(to, { text: message });
    res.json({ status: 'success', to, message_id: sent?.key?.id || null });
  } catch (err) {
    res.status(500).json({ status: 'error', message: err.message || 'Failed to send WhatsApp message.' });
  }
});

app.listen(PORT, HOST, () => {
  console.log(`[Norwell WA Bot] Listening on http://${HOST}:${PORT}`);
  startSocket();
});
