/**
 * JobMail Tracker — Gmail send relay (Google Apps Script)
 *
 * Why: Render's free tier blocks outbound SMTP, so the PHP server cannot talk to smtp.gmail.com.
 * This tiny web app runs inside YOUR Google account and sends the ready-made mail with the
 * Gmail API over HTTPS. The mail still goes out from your own Gmail address.
 *
 * Setup (5 minutes):
 *  1. Open https://script.google.com  ->  New project  -> paste this whole file into Code.gs
 *  2. Change SECRET below to any random text (you will paste the same text in the website Settings).
 *  3. Left sidebar: Services (+)  ->  Gmail API  ->  Add.
 *  4. Deploy -> New deployment -> type "Web app"
 *        Execute as: Me      Who has access: Anyone
 *     -> Deploy -> authorize with your Gmail account -> copy the Web app URL (ends with /exec).
 *  5. Website -> Settings -> Mail transport: "Apps Script relay", paste URL + SECRET -> Save -> Test relay.
 */
const SECRET = 'change-me-to-a-random-secret';

function doPost(e) {
  try {
    const req = JSON.parse(e.postData.contents);
    if (req.secret !== SECRET) return json_({ ok: false, error: 'Wrong relay secret' });

    if (req.action === 'ping') {
      return json_({ ok: true, email: Session.getEffectiveUser().getEmail() });
    }

    if (req.action === 'send') {
      const resource = { raw: req.raw };
      // keep follow-ups in the same Gmail thread
      if (req.inReplyTo) {
        const id = String(req.inReplyTo).replace(/[<>]/g, '');
        const found = Gmail.Users.Messages.list('me', { q: 'rfc822msgid:' + id, maxResults: 1 });
        if (found.messages && found.messages.length) resource.threadId = found.messages[0].threadId;
      }
      const sent = Gmail.Users.Messages.send(resource, 'me');
      const meta = Gmail.Users.Messages.get('me', sent.id, { format: 'metadata', metadataHeaders: ['Message-ID'] });
      const header = (meta.payload.headers || []).find(function (h) { return h.name.toLowerCase() === 'message-id'; });
      return json_({ ok: true, id: sent.id, threadId: sent.threadId, messageId: header ? header.value : null });
    }

    return json_({ ok: false, error: 'Unknown action' });
  } catch (err) {
    return json_({ ok: false, error: String(err) });
  }
}

function doGet() {
  return json_({ ok: true, service: 'JobMail relay' });
}

function json_(obj) {
  return ContentService.createTextOutput(JSON.stringify(obj)).setMimeType(ContentService.MimeType.JSON);
}
