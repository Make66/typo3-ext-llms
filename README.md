# llms.txt for TYPO3

`taketool/llms` serves `/llms.txt` for every site and language: a cached
Markdown index of the site for AI agents ([llmstxt.org](https://llmstxt.org/)).

- Title, summary and free-text context (RTE) come from site settings.
- Link sections are generated from the page tree, several levels deep.
- An `## Optional` section lists secondary links.
- The file is stored in the `pages` cache with page tags, so it is rebuilt
  when a listed page changes. Responses carry an ETag and support 304.
- `ModifyLlmsTxtSourcesEvent` lets a site package set the menu depth,
  excluded pages and optional pages.

## Installation

```
composer require taketool/llms
```

Add the site set `taketool/llms` to your site. Then fill in the settings
in the category "llms.txt (AI agents)".

Documentation: [Documentation/LlmsTxt.md](Documentation/LlmsTxt.md)
# typo3-ext-llms
