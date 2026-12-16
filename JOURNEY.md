# TradeLedger journey

**Total effort was about 6 hours across two days, roughly 1 hour under the 7-hour estimate.**
I counted AI-assisted work and test runs, excluded breaks and counted parallel work once. Time where Codex was actually working in the background is also counted - I asked it to keep a time log separately in a private file.

## Plan and estimates

| Work | Estimate |
| --- | ---: |
| Review the brief and plan | 15 min |
| Set up Laravel, Docker, PostgreSQL, Redis and Kafka | 45 min |
| Task 1 – Domain model and REST API | 30 min |
| Task 2 – Resilient Kafka ingestion | 90 min |
| Task 3 – Legacy SOAP pricing client | 30 min |
| Task 4 – PostgreSQL performance | 30 min |
| Task 5 – Frontend modernisation | 45 min |
| Final code review, test runs, additional regression tests and optional stretch goals | 75 min |
| PR review (Appendix A4) | 30 min |
| Re-test a clean start in a separate folder, run tests and finish documentation | 30 min |


 ## Actual:

Setup and the first API took just over half an hour together. Ingestion took
about an hour and a quarter, and the portal took a little over half an hour.
Pricing and reporting each took about an hour, twice my estimates. Real HTTP
failure tests and measuring index write costs accounted for much of the extra time.
Reviews, regression tests and the final write-up took the remaining hour and three quarters.

## Work log

Start times are rounded to the nearest quarter hour, they include time that codex spent working -  I asked it to track time in a private file for later. There may be a discrepancy of +/- 30 mins totally with actual time I spent reading and reviewing prompts.

### 15 December 2026

**09:00 · Setup.** I started Laravel, PostgreSQL, Redis and Kafka with Compose
and gave PHPUnit a separate database to protect demo data.

**14:45 · Accounts.** I seeded two clients and three accounts. The ownership
policy returns the same 404 for missing and foreign accounts.

**16:00 · Ledger.** A PostgreSQL row lock lasts for the transaction, avoiding
a separate Redis lease. The event UUID, position change and ledger posting
commit together, and a trigger keeps the balance in sync.

**20:00 · Kafka.** I saved early closes for settlement when the open arrived
so the partition could advance. Forcing a dead-letter delivery failure
confirmed the consumer held its offset until Kafka acknowledged the message.

**22:15 · Pricing.** A real HTTP stub exposed an option the mocked tests
missed. I replaced it with a progress callback and tested timeouts and
oversized responses.

### 16 December 2026

**00:00 · Reports.** I built the per-symbol summary and loaded one million
closed positions into an isolated stack.

**09:30 · Query plans.** A covering index cut the monthly query median from
19.229 ms to 0.821 ms. I accepted the [extra storage and write cost](docs/performance.md)
after verifying identical totals.

**10:15 · API limits.** I kept quotas in PostgreSQL so they survive Redis
outages. In a race for the last login slot, one request succeeded and one got 429.

**11:15 · Portal.** A Web Component let me [replace one jQuery widget at a time](docs/frontend-migration.md).
Private notifications trigger authorised reads, keeping balances out of socket messages.

**12:00 · Replays.** Two records arrived twice during a consumer restart.
Replaying ten more left the accounts, positions, ledger and event records unchanged.

**12:45 · Recovery.** Reverb exited with code zero when Redis failed,
so Docker left it down. Switching to `unless-stopped` restored automatic
recovery while preserving manual stops for polling tests.

**13:00 · Appendix A4.** I tried out the withdrawal logic from an earlier draft
with a fake payment provider to check that a repeated rejection only put the money back once.

**14:15 · Clean start.** All 273 tests passed, and all three balances reconciled.
Of 500 simulated records, 470 applied once, 25 were duplicates and five went
to the dead-letter topic.

**14:30 · Final checks.** [GitHub Actions](https://github.com/maticb/rostro/actions/runs/49811431050)
passed the Laravel and widget tests and Larastan at level 5.


**14:45 · Manual code review.** I opened a separate [PR for Appendix A4](https://github.com/maticb/rostro/pull/2)
and manually went over all the code again. I also re-ran a bunch of subagents to do the same.

**15:30 · Suggested fixes.** I wrote the comments on the PR in my own words.
I then gave a fresh GPT-6.3 subagent on Extra High just the PR and my comments
and asked it to suggest fixes in [code-review.md](docs/code-review.md).

## Assumptions and next steps

I assumed one full close per position, realised profit in account currency
and inclusive UTC report dates. I kept money as exact decimals and used
quotes for display only.

- **Deferred stretch goal.** I left the optional MT4/Iress integration note out of the submission.
- **With another day** I would flag ageing unmatched closes and automate the browser test for switching accounts during a socket outage.
- **Before production**
      - confirm the bridge and SOAP contracts
        -  test replicated Kafka failover, monitor consumer lag
      - replace demo credentials with managed secrets.

## AI use

I used OpenAI Codex for planning, implementation, tests, independent review
passes and documentation. 

GPT 6.3 came out just a day or so before, so I tried that on Extra High for the orchestrator/planning and spawning subagents mostly on Medium Due to the task giving quite detailed instructions, there weren't much manual decisions, mostly just confrimations.

I also used it to write tests (TDD- write tests that fail before implementation). Due to the nature of hte task and constraints, I didn't spend much time reviewing the tests code, mostly focusing on the actual implementation only as far as manual reviews go. 
Also checked the results with real service outages, PostgreSQL lock contention, Chromium walkthroughs and a separate Python
decimal calculation of trade profits.


