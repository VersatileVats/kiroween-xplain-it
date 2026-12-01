---
inclusion: manual
---

# Log Progress to kiro_ai_logs.md

Add a short, readable entry to `kiro_ai_logs.md` in the workspace root describing what is new in the project since the last entry, and how Kiro was used to build it. This is the only file you may write for this task.

The log is a development diary for people who don't read code, such as hackathon judges, teammates, or the author months later. A reader should understand an entry in about 20 seconds.

## Gather the facts (don't show them in the log)

1. Read `kiro_ai_logs.md`. If it does not exist, create it with:

   ```
   # Kiro AI Logs

   A plain-language diary of how **xplain it!** was built with Kiro.
   ```

2. Run this ONE shell command from the workspace root. It prints the current time, the cutoff (the time of the last `## ` entry, or the project start if there is none), and the files changed since then. Do not split it up and do not guess the time.

   ```powershell
   Get-Date -Format 'yyyy-MM-dd HH:mm zzz'; $last = Select-String -Path kiro_ai_logs.md -Pattern '^## (\d{4}-\d{2}-\d{2} \d{2}:\d{2})' | Select-Object -Last 1; $cut = if ($last) { [datetime]$last.Matches[0].Groups[1].Value } else { [datetime]::MinValue }; "CUTOFF: $cut"; Get-ChildItem -Recurse -File | Where-Object { $_.LastWriteTime -gt $cut -and $_.FullName -notmatch '\\(vendor|\.phpunit\.cache|node_modules|\.git)\\' -and $_.Name -notin @('.env','config.local.php','kiro_ai_logs.md') } | Sort-Object LastWriteTime | ForEach-Object { $_.LastWriteTime.ToString('yyyy-MM-dd HH:mm') + '  ' + $_.FullName.Substring((Get-Location).Path.Length + 1) }
   ```

3. Read `.kiro/specs/*/tasks.md` with the file-reading tool, not the shell. Find the work that was finished after the cutoff and that earlier entries don't already describe.
4. Skim the changed files only as much as you need to understand what each change does for the product. Never open or quote `.env` or `config.local.php`.
5. Also use anything relevant from the current chat, such as decisions made, bugs fixed, or Kiro features used.

**If nothing meaningful is new, don't write anything.** Reply "Nothing new to log since <cutoff>." Changes to `.kiro/` files, or to the log itself, only count when they change how Kiro is set up for the project, such as a new spec, steering rule, or hook.

## Write the entry

Append one entry at the end of the file, preceded by a blank line, in exactly this shape:

```
## YYYY-MM-DD HH:mm — <Short title, 3 to 7 words>

<2 to 4 plain sentences: what the project can do now that it couldn't before, and why it matters to a user or to the project.>

**How Kiro helped**
- <One line per Kiro feature actually used, at most 3 lines>

**Up next:** <one short sentence>
```

### Style

- Write for a smart non-programmer. Use everyday words and describe outcomes ("visitors can now search the catalog"), not implementation ("added search_direct()").
- A light touch of technical terms is fine when it helps, for example "database", "AI matching", "automated tests", "property-based tests", "spec". Explain a term in a few words the first time if it isn't obvious.
- Group related work into one idea. Twenty new test files become one phrase, such as "around 40 automated checks now guard the credit math".
- Name the Kiro features that were really used, for example spec-driven development (requirements → design → tasks), steering rules, agent hooks, the agent writing and running tests, or debugging in chat. Don't claim a feature that the evidence doesn't show.
- Use a numbers-only summary when it helps, for example "17 of 17 spec tasks done".

### Hard limits

- At most about 120 words per entry, not counting the heading.
- No file paths, function names, code, commands, error text, or task-number lists.
- Never mention secrets or their values: no API keys, passwords, tokens, database credentials, or contents of `.env` / `config.local.php`.
- Never edit, reorder, or delete earlier entries, and never repeat work they already describe.
- Make no other changes to the project.
- After writing, reply with one line giving the entry's timestamp and title.
