# Security Policy

> [!IMPORTANT]
> Most reports we receive are duplicates. Read [Before reporting](#before-reporting) first.

[Scope](#scope) · [Where to report](#reporting) · [Reporting by email](#reporting-by-email) · [Follow-up, CVEs and credit](#after-you-send-your-report)

## Scope

This repository accepts reports for **GLPI core only**. If the vulnerability is in a plugin or other third-party software, follow that project's security policy. If you are unsure where to report it, contact its maintainers privately.

## Before reporting

- Check the [version requirements](#supported-versions) and reproduce the issue on the latest patch release of the affected branch. For the newest branch, run `docker pull glpi/glpi:latest`.
- Search the [published advisories](https://github.com/glpi-project/glpi/security/advisories) and the [security issues](https://github.com/glpi-project/glpi/issues?q=label%3Asecurity). If your finding relates to an existing issue, [email us the link](#related-vulnerabilities).

## Reporting

**Does the vulnerability affect only GLPI 10?** We accept only High or Critical reports for that version. Send them to **security@glpi-project.org**. They remain private.

For [supported versions](#supported-versions), check the private reporting criteria below before opening a public issue. You do not need to calculate a CVSS score.

### Private reports

**Email security@glpi-project.org** if either condition applies, even if you estimate the severity as Medium or Low.

- The attacker is unauthenticated or uses a simplified-interface profile (e.g. *Self-Service*). This includes availability bugs that anyone can trigger without signing in.
- The issue leads to code execution, SQL injection, authentication or MFA bypass, account takeover, privilege escalation to another profile, or disclosure of secrets (such as passwords or API tokens), regardless of the attacker's profile.

> [!CAUTION]
> Keep private reports confidential until [disclosure is permitted](#when-can-i-disclose-the-vulnerability). **When in doubt, email us.**

### Related vulnerabilities

**Email security@glpi-project.org before posting new details publicly** if your finding relates to another vulnerability. This applies regardless of severity, even if all the issues are already public.

Use [one email thread per vulnerability](#how-many-emails-should-i-send). In each email, link to existing issues or refer to the other reports by subject. Explain how the findings relate and what impact they have together. This helps us prioritize fixes. We assess the severity of each vulnerability separately.

### Public reports

If your finding is unrelated to other vulnerabilities and falls outside the private reporting criteria, use GitHub.

- **[Open a public issue](https://github.com/glpi-project/glpi/issues/new?template=bug_report.yml)** with `[Security]` at the start of the title if the attacker needs a standard-interface profile (e.g. *Technician*, *Admin*). This covers most missing permission checks and cross-entity access.
- **Open an issue or a pull request** for availability bugs and hardening suggestions.

## Reporting by email

Send the full report and attachments to **security@glpi-project.org**. We do not create accounts on third-party platforms to read reports.

### How many emails should I send?

**Start a new email thread for each vulnerability.** Group findings only when they share the same root cause and the same fix.

| Findings | What to send |
| --- | --- |
| One fix to a shared permission check protects several pages | One report listing the affected pages |
| The same vulnerability affects several GLPI versions | One report listing the affected versions |
| Similar bugs require independent fixes | Separate reports |
| Unrelated vulnerabilities found during the same audit | Separate reports |
| The impact depends on combining distinct vulnerabilities | Separate emails. [Cross-reference the reports](#related-vulnerabilities) in each email. |

### Email checklist

- **Write a short, specific subject line** identifying the vulnerability and the affected feature. For example, use `Unauthorized access to private ticket follow-ups`. Avoid generic subjects like `Security report`. We may reuse your subject as the title of the issue, advisory or pull request fixing the vulnerability.
- **For credit and GitHub notifications**, include your GitHub username (`@username`) in your first email so we can add you as an observer to the private advisory. We only credit GitHub accounts and cannot use personal names such as `John Smith`. We may omit usernames supplied later from the advisory and other published materials.
- **To remain anonymous in the published advisory**, leave your GitHub username out of your emails. No separate request is needed.

### Required information

Use this outline for each report. Omit generic background and repeated impact claims.

- Reporter (optional)
    - GitHub username (`@username`). Omit this field to remain anonymous.
- Setup
    - Affected [GLPI version](#supported-versions), Docker image tag and digest.
    - Preconditions and privileges required for the attacker.
    - Settings changed from defaults, with original/new values and reasons (including profile rights, entity assignments/recursion, and PHP/web-server overrides).
- Description
    - Description of the root cause of the vulnerability, with references to relevant code. Use GitHub permalinks whenever possible.
    - Impact and the security boundary crossed.
- Exploit Scenario
    - Give concise, human-readable steps to reproduce the issue on a clean install using the [official Docker setup](https://github.com/glpi-project/docker-images). Pull the latest patch release of the affected branch (`glpi/glpi:latest` for the newest branch) and verify the steps manually before submitting.
    - Provide a working proof of concept (e.g. a script or HTTP request collection) so we can reproduce the issue and verify the fix. Attach the file instead of pasting code into the email body.
- Recommendation
    - Suggest how to address the issue. Do not attach a patch to your report.

## After you send your report

### Where should I send additional information?

- **Links between vulnerabilities** should go [by email](#related-vulnerabilities), even for public issues.
- **Other technical information about the vulnerability or its fix** belongs in the corresponding private GitHub advisory or public issue. This includes additional evidence, reproduction steps and patch feedback. If you reported by email and do not yet have access to an advisory or issue, reply to the original email thread.
- **For everything else**, including questions about credit or anonymity, email security@glpi-project.org. Reply to the original thread if you have one.

If evidence is missing, we send one email listing what we need. You have **seven days** to complete the report before we close it. Missing evidence does not invalidate a finding. We may reopen the report once it is complete.

### How will I receive updates?

We receive a high volume of reports, so our **first reply may take 15 days or more**.

Once we accept your report, **we will address it**. We prioritize vulnerabilities by severity, so lower-severity issues may take a long time to resolve.

**Follow the issue or advisory on GitHub** to receive notifications as work progresses. Without your GitHub username, we cannot add you to a private advisory, so you will not receive updates from it. We do not send separate status emails. There is no need to ask for updates.

### What if GLPI rates my private report Medium or Low?

**Wait for our instructions before posting anything publicly.** During triage, we may open a public issue ourselves or ask you by email to open one. We sometimes handle Medium vulnerabilities privately.

### Will GLPI publish a CVE?

Only vulnerabilities that the GLPI security team rates **High or Critical** qualify for a CVE. The [final severity](#scoring) may differ from your estimate.

| Final severity | GHSA and CVE identifiers | Advisory publication |
| --- | --- | --- |
| High or Critical | Yes | One month after we release the fix |
| Medium or Low | No | No public advisory |

We publish nothing for vulnerabilities that affect [only GLPI 10](#supported-versions), regardless of severity.

### Will I receive credit?

If we publish an advisory, we credit the **GitHub username** you provided in your first email. We cannot guarantee credit for usernames supplied later. If you omit your username from your emails, you remain anonymous in the published advisory.

We do not offer monetary rewards.

### When can I disclose the vulnerability?

For private reports, **wait until we publish the security advisory** before sharing any details publicly, including blog posts or proof-of-concept code. This applies even after we release the fix.

If we do not plan to publish an advisory, follow the report on GitHub. A resolution notification does not authorize disclosure. Keep the details private unless the GLPI security team explicitly approves publication.

Premature disclosure ends our engagement.

## Supported versions

| GLPI version | Reports accepted |
| --- | --- |
| 12.0.x | All severities |
| 11.0.x | All severities |
| 10.x | High or Critical only, by private email |
| Earlier versions | None |

For supported branches (11.0.x and 12.0.x), please verify the issue on the latest patch release. We close reports against older patch releases without review.

**GLPI 10 is no longer supported.** We still accept reports of High or Critical vulnerabilities by email. We keep findings that affect only GLPI 10 private. We publish no advisory, CVE or other public notice for them.

## Scoring

GLPI uses CVSS v4.

During triage, GLPI uses the following convention for the **Privileges Required (PR)** metric:

| Attacker privilege level                                          | PR   |
|-------------------------------------------------------------------|------|
| Unauthenticated                                                   | None |
| Profile using the simplified interface (e.g. *Self-Service*)      | Low  |
| Profile using the standard interface (e.g. *Technician*, *Admin*) | High |

Reports scoring an attacker with a standard-interface profile as PR:L will be re-scored accordingly.

## AI-assisted reports

AI tools are welcome as part of disciplined research — verify findings against a running install before submitting. Reports that reference functions, hooks, or behaviors that do not exist in the codebase will be closed as hallucinations, and repeat offenders will be deprioritized.
