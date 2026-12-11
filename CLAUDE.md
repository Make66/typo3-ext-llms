# llms

`taketool/llms` (extension key `llms`) serves `/llms.txt` and the opt-in `/llms-full.txt` (command `llms:generate`) per site and
language: a cached Markdown index of the menu for AI agents. Site set
`taketool/llms`, settings `llms.*`.

We comment in docs, not in code. Explanation belongs in `Documentation/`,
not in inline comments.

## Source of truth and testing

The source of truth lives in `~/github/typo3-ext-llms/`, which is a symlink
to `~/dev/ddev/t3v14/packages/llms`. Testing happens in `~/dev/ddev/t3v14/`
(`vendor/taketool/llms` is symlinked by the composer path repository, no sync
needed).

## Git

Always `git add` every new file you create (no commit unless asked).
Every editor-visible label needs a German translation (`de.*.xlf`).

## Documentation

@Documentation/LlmsTxt.md

Integration in this project (page type 1730, bootstrap_package navigation as
sources, tenant configuration tab): `packages/sitepackage/Documentation/LlmsTxt.md`.
