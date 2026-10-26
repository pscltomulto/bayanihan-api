# Authenticating requests

To authenticate requests, include an **`Authorization`** header with the value **`"Bearer {YOUR_TOKEN}"`**.

All authenticated endpoints are marked with a `requires authentication` badge in the documentation below.

Sign in with <code>POST /api/v1/auth/otp/request</code> and <code>POST /api/v1/auth/otp/verify</code>; send the returned <code>bayn_…</code> token as <code>Authorization: Bearer</code>.
