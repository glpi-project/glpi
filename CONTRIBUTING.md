# Contributing to GLPI

Thank you for considering a contribution. Please read this document before opening an issue or pull request.

> [!CAUTION]
> **Reporting a security issue in GLPI core?** Open a public issue or pull request only when [SECURITY.md](SECURITY.md) allows it. When in doubt, email security@glpi-project.org.

## Scope

This repository covers **GLPI core only**. For vulnerabilities in plugins or other third-party software, follow the [reporting guidance for those projects](SECURITY.md#scope). Send other plugin issues and feature requests to the relevant plugin repository.

Issues, pull requests, commit messages, and code comments must be in **English**.

Issues are handled on a best-effort basis. For guaranteed support, see [GLPI Network](https://glpi-network.com) or our [official partners](https://glpi-project.org/partners/).

## Where things go

- **GLPI core security issue** — follow the [security reporting instructions](SECURITY.md#reporting) to choose between private email and a public report.
- **Other bug reports** — open an issue using the bug template. We close reports we cannot reproduce.
- **Feature proposal** — open an issue using the "contribution request" template *before* writing code. We will tell you whether the change belongs in core, in a plugin, or not at all.
- **Idea without implementation** — use [suggest.glpi-project.org](https://suggest.glpi-project.org) and upvote existing entries. Issues opened as "please add X" without a discussion or PR will be redirected there.
- **Usage questions** — use the [forum](https://forum.glpi-project.org). Questions opened as issues will be closed.

## Plugin-first

If a feature can live as a plugin, it should. Core accepts changes that touch shared infrastructure (data model, framework, security, accessibility) or that the majority of users need. Niche features become plugins — we will help you scope the API surface you need.

## Pull requests

Trivial fixes (typos, broken links, small documentation corrections) may be submitted as PRs directly.

For all other changes, a pull request is reviewed only after these conditions are met:

1. A linked issue exists and the change has been agreed.
2. Tests cover the new behavior or the bug being fixed. PRs without tests are closed.
3. CI passes — static analysis, code style, and the test suites.
4. The PR description discloses whether AI tools were used and how.

Keep your branch up to date with the target branch. We rebase and squash on merge.

Coding standards and the local CI workflow are documented in the [GLPI developer documentation](https://glpi-developer-documentation.readthedocs.io).

## AI-assisted contributions

AI tools are welcome when used by someone who understands the change. Disclose tool use in the PR description.

Commits must be authored under your own name and email — not by an AI agent or LLM provider account. PRs containing commits owned by an AI service will be returned for re-authoring.

Contributions that reference functions, hooks, or APIs that do not exist in the codebase will be closed as hallucinations. Repeat offenders will be banned.