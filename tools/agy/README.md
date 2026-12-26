# Delegating reviews to Antigravity (agy)

Development tooling, not part of the plugin. `delegate.py` sends a read-only task to the `agy` CLI and keeps
the structured answer. Claude Code orchestrates: it writes the task, checks each finding against the code, and
is the only one that changes the repository.

**Delegating sends the listed files to Google.** List only what the task needs.

```
python3 tools/agy/delegate.py selftest                   # after every agy update
python3 tools/agy/delegate.py run tools/agy/example-task.json
python3 tools/agy/delegate.py status [task-id]
python3 tools/agy/delegate.py cancel <task-id>
python3 tools/agy/test_delegate.py                       # offline rules, no agy needed
```

Needs Linux with `agy` (signed in once), `bwrap`, `xdg-dbus-proxy` and a running keyring. Inside Claude Code
it must run outside the command sandbox, which hides the keyring and blocks nested namespaces.

## Task file
`id`, `scope`, `deliverable`, `acceptance` (list) and `files` (paths) are required. `ref` (default `HEAD`)
selects the commit and `depends_on` lists task ids that must have succeeded. The owner is always
Antigravity and it gets read-only copies, so two agents never edit the same file.

Results are in `.agy-tasks/<id>/` (ignored by git): `status.json`, `result.json` (the answer is in
`structured_output`), `events.ndjson` (every tool call) and `stderr.log`.

`--resume` continues the previous conversation. Running a task again without it starts fresh. Exit codes:
0 succeeded, 1 failed, 2 refused, 3 timed out, 4 cancelled.

## Why the sandbox
Do not run `agy` on this code any other way without checking your settings. A headless run can execute
commands and write files without asking, even in `request-review` mode (seen with agy 1.6.2).

| Risk | What stops it |
|---|---|
| Running commands | No shell or other program exists in the sandbox; `command(*)` is also denied |
| Writing the files under review, or its own deny rules | Mounted read-only |
| Reading your home, keys or config | Not mounted; agy gets an empty home |
| Reaching systemd or other D-Bus services | A proxy passes only the secret service |
| Your MCP servers, allowlist and trusted folders | The empty home has none |
| Sending untracked files or secrets | Only committed files; key files and token patterns are refused |

**Limits.**
- agy needs the network to reach Google, and the sandbox shares the host's, including services on this
  machine and the LAN. Its web tools are denied and a run that uses one is marked failed, but that is agy's
  own enforcement, not the sandbox's.
- agy itself can read the **whole** keyring through the proxy, not only its own login. Its tools cannot, because
  there is no program to run. A separate login for delegated runs would remove this.
- The secret check is a pattern list, not a guarantee. Choose `files` with care.

## When to delegate
Worth it for an independent second opinion on a finished change: architecture or ADR review, code and
security review, test strategy, documentation. Not for small changes, anything quick to check directly, or
work that must run tests (agy cannot here).

Give the files needed to judge the work, including tests and the fixtures they use: agy cannot list or search.
Treat findings as claims. Verify each against the code before acting; record what was rejected.
