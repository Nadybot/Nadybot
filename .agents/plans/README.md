# Plans

Plans, design decisions and open questions of ongoing work, one file per topic
(`kebab-case-topic.md`). They live here, in the repository, never in an agent's local memory,
so every agent and every person sees the same state.

## A plan file

```markdown
# Title

Status: planning | in progress | blocked (why)

## Goal
What is built and why, in a few sentences.

## Decisions
- **2026-12-16** What was decided. *Why:* the reason, if it is not obvious.

## Open questions
- What still needs an answer, and from whom.

## Steps
- [ ] 1. …
- [x] 2. …
```

## Rules

- Read the plan of a topic before working on it.
- Update it whenever a decision is made or a step is done, not only at the end.
  Decisions keep their date; a changed decision is rewritten, with the new date.
- Language and API design are decided by the maintainer: a proposal stays an open question
  until it is decided.
- When a plan is finished, its lasting content (formats, rules, behaviour) moves into the
  specs and docs of the code it belongs to, and the plan file is deleted. Its history stays
  in git.
