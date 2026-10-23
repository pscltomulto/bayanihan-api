# Bayanihan Claude Code kit

Drop these files into the root of your Laravel repository (or an empty folder you'll create it in).

```
CLAUDE.md                               project memory: stack, golden rules, team workflow, Lavish loop
docs/BUILD_PLAN.md                      phases 0–10 with "done when" checks
docs/spec.md                            ← export from the doc (see below)
docs/database.md                        ← export from the doc (see below)
docs/decisions/                         decision records from /interview
design/                                 approved Lavish designs
.claude/settings.json                   allowed commands (tests, pint, phpstan, lavish) and blocked ones (push, share, prod migrations, .env)
.claude/agents/                         the team
  planner.md            plan + Lavish design (opus)
  test-engineer.md      Pest tests from the plan
  executor.md           implements one task at a time
  verifier.md           pint, phpstan, migrations, tests + acceptance criteria (haiku)
  code-reviewer.md      correctness and conventions (opus, read-only)
  security-reviewer.md  money, privacy, permissions (opus, read-only)
.claude/commands/
  team-build.md         /team-build <phase|feature>   full multi-agent pipeline
  interview.md          /interview <idea>             clarify before planning
  verify.md             /verify                       quality gate + fix loop
  design-review.md      /design-review <thing>        Lavish design only, no code
  build-phase.md        /build-phase <n>              simpler single-agent path
  new-endpoint.md       /new-endpoint <...>
  new-admin-resource.md /new-admin-resource <screen>
  audit-money.md        /audit-money
  audit-privacy.md      /audit-privacy
```

## Setup

1. Export the spec doc's **spec** tab as `docs/spec.md` and its **Database (MySQL)** tab as `docs/database.md`. Re-export whenever the doc changes.
2. Install Node.js (Lavish runs through `npx`). Optional: `npx skills add kunchenguid/lavish-axi --skill lavish`, and `export LAVISH_AXI_TELEMETRY=0` to turn off Lavish's anonymous telemetry.
3. Add `.claude/state/` to `.gitignore`.
4. Install Claude Code and run `claude` in the project folder.

## The team workflow

```
/team-build 2
```

| Stage | Who | What you do |
| --- | --- | --- |
| 0 Start | lead | — (clean tree, new branch `team/<run-id>`) |
| 1 Plan | planner | Answer any BLOCKING question |
| 2 Design review | Lavish | Comment in the browser, approve |
| 3 Tests first | test-engineer | — |
| 4 Build | executor, one commit per task | — |
| 5 Verify | verifier | — |
| 6 Review | code-reviewer + security-reviewer | — |
| Fix loop | executor → verifier → reviewers, max 3 rounds | Decide if it stops early |
| 7 Report | lead | Review the branch and merge it yourself |

If a session ends mid-run: `/team-build resume <run-id>`.

For a vague idea, start with `/interview <idea>`; it writes a decision record and tells you what to update in the spec doc.

## Optional: oh-my-claudecode itself

This kit copies the *shape* of [oh-my-claudecode](https://github.com/Yeachan-Heo/oh-my-claudecode) (interview → plan → team exec → verify → fix) using Claude Code's built-in subagents, tuned to Bayanihan's rules. If you'd rather use OMC directly, install it inside Claude Code:

```
/plugin marketplace add https://github.com/Yeachan-Heo/oh-my-claudecode
/plugin install oh-my-claudecode
/omc-setup
```

Then use its `/deep-interview`, `/ralplan` and `/team` commands. `CLAUDE.md` and the agents here still apply. Use only one orchestrator per session: either `/team-build` or OMC's `/team` / `/autopilot`, not both.

## Tips

- Review phases 2 (wallet), 5 (applications) and 9 (payments) most carefully; read the security-reviewer's findings yourself.
- The opus agents cost more; switch `model:` in an agent file to `sonnet` if usage gets high.
- Payments stay on the FakeGateway until the legal review and provider onboarding are done.
