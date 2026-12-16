# Migrating the positions widget

Start with the read-only positions table. A Web Component can mount inside
the current jQuery page and move to a new portal later.

## Establish parity

Make rollback safe first. Patch the legacy renderer to insert text nodes,
enforce account ownership on the server and make its timer cancellable.
Keep the old endpoint available for cached pages. Compare both views using
the same trades, including negative profit, long comments, empty accounts
and tickets beyond JavaScript’s safe integer range. Agree with the trading
team on the meaning of profit. This feed reports realised profit at close.
Open positions show zero realised profit. Unrealised P/L is unavailable.

## Switch one mount point

Use a server-side flag, sticky per client. Keep navigation and sign-in
unchanged. Map the selected MT5 login to an authorised account ID. Stop
the old timer and abort in-flight requests before mounting one
`<trade-positions>` in the same slot. Scope its stylesheet to the element.

Pass the token through a JavaScript property. Keep it out of markup, URLs
and browser storage. Authorise each read and private subscription. Discard
rows, listeners and requests on account change. Poll during disconnects
and reread on reconnect. Unmount and revoke the session on sign-out.

## Roll out and roll back

Try staff accounts first, then a small client cohort. Test keyboard and
phone use, HTML in comments, expired tokens, rapid account changes and
socket loss on a busy account. Compare render delays, stale views, HTTP
429s and subscription failures by version. Exclude client data from metrics.

Pause expansion on regressions. For a wrong-account display, disable the
new path immediately and investigate. Turning off the flag must unmount
the component and restore the patched widget. Retain the previous bundle
and API contract until old traffic disappears. Repeat for the next section.
