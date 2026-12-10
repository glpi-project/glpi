# Security Policy

> [!IMPORTANT]
> Most reports we receive are duplicates. Read [Before reporting](#before-reporting) first.

## Before reporting

- Reproduce on the latest patch release of a supported branch. The simplest way: `docker pull glpi/glpi:latest`.
- Search the [published advisories](https://github.com/glpi-project/glpi/security/advisories) and the [security issues](https://github.com/glpi-project/glpi/issues?q=label%3Asecurity).

## Reporting

Apply the first rule that matches.

1. **Email security@glpi-project.org** if the attacker is unauthenticated or uses a simplified-interface profile (e.g. *Self-Service*), or if the issue leads to code execution, SQL injection, authentication or MFA bypass, account takeover, privilege escalation to another profile, or disclosure of secrets.
2. **[Open a public issue](https://github.com/glpi-project/glpi/issues/new?template=bug_report.yml)** prefixed with `[Security]` if the attacker needs a standard-interface profile (e.g. *Technician*, *Admin*). This covers most missing right checks and cross-entity access. These issues are Medium or Low and fixed in public.
3. **Open an issue or a pull request** for availability bugs and hardening suggestions (see [threat model](THREAT_MODEL.md)).

When in doubt, email us. We redirect rule 2 emails to public issues.

> [!CAUTION]
> Never publish a rule 1 issue in public issues, pull requests or discussions.

We do not accept GitHub Security Advisory direct submissions, and we will not create accounts on third-party platforms to receive reports. All information must be sent by email or, once an advisory is opened, posted directly in that advisory.

## One email per vulnerability

Send a separate email for each unrelated vulnerability. Do not bundle unrelated issues into a single thread, and do not reply to an existing report thread to raise a new, unrelated one. This keeps triage, severity assessment, and advisory tracking clean — one report, one thread, one advisory.

This is distinct from the grouping rule below: instances sharing the *same root cause and repair* stay in one report; unrelated vulnerabilities each get their own.

Planning more than five reports (research campaign, automated audit)? Email us first.

## Required information

Incomplete reports are returned once with a consolidated request for missing evidence and **closed** if not completed within seven days. Reports may be reopened when completed; missing evidence does not make a finding invalid.

Use the following structure for your reports:

- Setup
    - Affected GLPI version (see below), Docker image tag and digest.
    - Preconditions and privileges required for the attacker.
    - Settings changed from defaults, with original/new values and reasons (including profile rights, entity assignments/recursion, and PHP/web-server overrides).
- Description
    - Description of the root cause of the vulnerability, with references to relevant code. Use GitHub permalinks whenever possible.
    - Impact and the security boundary crossed.
- Exploit Scenario
    - Concise, human-readable steps to reproduce the issue from a clean install using the current [official Docker setup](https://github.com/glpi-project/docker-images). Use a freshly pulled image of the latest patch release of the affected supported branch (`glpi/glpi:latest` for the newest branch). Focus on reproducing the issue rather than explaining the vulnerability, and perform the steps manually before submitting the report.
    - Working proof of concept (Python, PHP, ...) to validate and reproduce the issue; and then make sure it gets fixed. Attach it as a file (script, HTTP request collection, etc.) rather than pasting source code inline in the email body to keep reports readable and reproducible, and avoids mangling by mail clients (indentation, quoting, encoding).
- Recommendation
    - Suggest how to address the issue.
    - Do not attach a patch to the report. The GLPI team will offer you the opportunity to review its patch before publication.

Omit generic background and repeated impact claims.

If you have a GitHub account, include your username so we can add you as observer when the advisory is opened.

## Scope

**In scope:** GLPI core, official releases.

We only accept issues with demonstrated impact on confidentiality or integrity.

**Out of scope:** third-party plugins (report to plugin maintainers), the GLPI Inventory Agent, Teclib'-operated websites, self-modified installs, hosting providers, standalone social engineering, hardening suggestions without a working exploit, scanner output without verification, out-of-date versions.

## Supported versions

| Version | Supported |
| ------- | --------- |
| 12.0.x  | ✔️        |
| 11.0.x  | ✔️        |
| < 11.0  | ❌        |

Only the latest patch release of each supported branch is in scope. Reports against older patch versions are closed without review — please upgrade and verify the issue still exists before reporting.

## Scoring 

GLPI uses CVSS v4.

During triage, GLPI uses the following convention for the **Privileges Required (PR)** metric:

| Attacker privilege level                                          | PR   |
|-------------------------------------------------------------------|------|
| Unauthenticated                                                   | None |
| Profile using the simplified interface (e.g. *Self-Service*)      | Low  |
| Profile using the standard interface (e.g. *Technician*, *Admin*) | High |

Reports scoring an attacker with a standard-interface profile as PR:L will be re-scored accordingly.

## Disclosure

Only **High and Critical** vulnerabilities will receive a GHSA identifier and a CVE identifier.
Do not request a CVE identifier yourself.
Their advisory will be published one month after the fix release.
You will receive credit on the advisory unless you request anonymity. Unilateral disclosure before a fix ships ends our engagement.

**Medium and Low** vulnerabilities are handled in public GitHub issues and fixed in public pull requests. They do not receive a security advisory, a GHSA identifier, or a CVE identifier.

The same applies to reports submitted with a High or Critical severity that the GLPI security team re-scores as Medium or Low during triage. The final severity is the one assessed by the security team.

We do not offer monetary rewards.

## AI-assisted reports

AI tools are welcome as part of disciplined research — verify findings against a running install before submitting. Reports that reference functions, hooks, or behaviors that do not exist in the codebase will be closed as hallucinations, and repeat offenders will be deprioritized.
