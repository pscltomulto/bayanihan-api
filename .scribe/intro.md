# Introduction



<aside>
    <strong>Base URL</strong>: <code>https://api.example.test</code>
</aside>

    The JSON API behind the Bayanihan app: neighbours in Dumaguete post everyday tasks with a points reward held in escrow, verified locals apply, and the worker is paid in points (1 point = ₱1) once the poster confirms.

    <h3>Signing in</h3>
    Request a code with <code>POST /api/v1/auth/otp/request</code>, then exchange it with <code>POST /api/v1/auth/otp/verify</code>. Send the returned token on every other call as <code>Authorization: Bearer {token}</code>. Tokens expire after a stretch without use.

    The web app (on an origin in <code>FRONTEND_URLS</code>) gets no token: it signs in on a session cookie. It calls <code>GET /api/v1/auth/csrf</code> first, keeps the <code>csrf_token</code> in memory and sends it as <code>X-CSRF-TOKEN</code> on every POST, PUT, PATCH and DELETE, with <code>credentials: 'include'</code>. The code check answers <code>{is_new, csrf_token, user}</code> and starts the session; use the new <code>csrf_token</code> from then on. A missing or wrong token is a 419 <code>PAGE_EXPIRED</code>. Before sign-in the session lasts 120 minutes; signed in, it ends after 30 days without a request. A 401 on a session means it has ended: call <code>GET /api/v1/auth/csrf</code> again before signing in. The web app is the only browser client; it can't register push devices yet (403 <code>WEB_PUSH_NOT_AVAILABLE</code>). Real-time sockets must come from a web app origin.

    <h3>Terms and Privacy consent</h3>
    <code>user.consent</code> (in the sign-in answer and on <code>GET /api/v1/me</code>) gives the current Terms of Service and Privacy notice versions and whether the user still has to accept them. Show the "Before you start" screen whenever <code>consent.required</code> is true, not only for a new account, and record the acceptance with <code>POST /api/v1/me/consents</code> and the versions shown. Until then every write answers 403 <code>CONSENT_REQUIRED</code>; reads, sign-out and the consent call stay open. Declining records nothing: sign out. <code>POST /api/v1/me/verification</code> also needs the ID and selfie consent version in <code>id_consent_version</code>. A 422 on a version means the text changed: reload it.

    <h3>Headers</h3>
    Send <code>Accept: application/json</code> on every request, and <code>Content-Type: application/json</code> with a JSON body (multipart for photo uploads).

    <h3>Errors</h3>
    Every error has the same shape: <code>{"message": "...", "code": "SNAKE_CASE_CODE", "errors": {...}}</code>. Branch on <code>"code"</code>, show <code>message</code>. Validation fails with 422, a missing or expired token with 401, a forbidden action with 403, an unknown ulid with 404, an action the task's current state doesn't allow with 409.

    <h3>Idempotency-Key</h3>
    Posting a task, cash-ins and cash-outs need an <code>Idempotency-Key</code> header (8 to 64 letters, digits, dashes or underscores). Retrying with the same key and the same body returns the first result instead of acting twice; the same key with a different body is a 409 <code>IDEMPOTENCY_CONFLICT</code>.

    <h3>Paging</h3>
    Lists use cursor pagination: follow <code>links.next</code> (or send <code>cursor</code> from <code>meta.next_cursor</code>) until it is null. The two reference lists (<code>GET /api/v1/barangays</code>, <code>GET /api/v1/categories</code>) are the exception: the whole active list in one answer, with an <code>ETag</code> to send back in <code>If-None-Match</code> for a 304.

    <h3>Route keys</h3>
    Users, tasks, applications, disputes, cash-ins and cash-outs are addressed by their 26-character ulid, never a numeric id.

    <h3>Rate limits</h3>
    Every route is rate limited, per signed-in user (per address before sign-in). Over the limit the answer is 429 with code <code>TOO_MANY_REQUESTS</code> (or <code>OTP_LOCKED</code>), a <code>Retry-After</code> header in whole seconds and the same number in <code>errors.retry_after</code>. Chat limits also name themselves in <code>errors.limit</code>: <code>chat_text</code> or <code>chat_photo</code>.

    | Routes | Limit |
    | --- | --- |
    | Health check | 300 a minute per address |
    | CSRF token (web app) | 120 a minute per address |
    | Sign-in code request and check | per phone, per address and overall, set by the operator |
    | Sign out, sign out everywhere | 10 a minute |
    | My profile, tasks, jobs, applications, notifications; task, application, chat and dispute reads | 120 a minute together |
    | Other users' profiles and ratings | 60 a minute |
    | Profile and skills changes | 30 an hour |
    | Device registration | 10 an hour |
    | Chat channel authorisation | 60 a minute |
    | Task feed / fee quote | 120 / 60 a minute |
    | Posting and cancelling tasks | 20 an hour |
    | Applying / application decisions / application messages | 20 / 60 / 30 an hour |
    | Start, proof, confirm, cancel requests | 30 an hour |
    | Chat messages / chat images / read marker | 30 a minute / 20 an hour / 120 a minute |
    | Profile / task / ID photos | 10 an hour / 30 an hour / 3 a day |
    | Ratings / disputes / reports | 20 an hour / 20 an hour / 10 an hour and 30 a day, and 100 an hour per address |
    | Wallet reads / cash-ins / cash-outs / payout accounts | 60 a minute / 10 an hour / 5 an hour / 10 a day |
    | Signed photo links | 60 a minute per photo and address |

