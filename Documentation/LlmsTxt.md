# llms.txt

Every site that uses the site set `taketool/llms` serves `<language base>/llms.txt`
(e.g. `https://example.org/llms.txt`, `https://example.org/en/llms.txt`): a short
Markdown index of the website following [llmstxt.org](https://llmstxt.org/).
It is an index only, without page text. Links point to the normal page URL,
or to a reduced page version when the integrator sets a page type
(`llms.pageType`, see below).

## Structure

```
# <title>

> <summary>

<additional context (RTE, converted to Markdown)>

## <top-level menu page with subpages>
- [Page](https://…/page): <note>
  - [Subpage](https://…/page/sub): <note>

## More pages
- [top-level pages without subpages](…)

## Optional
- [Imprint](…)
```

| Part | Source |
|---|---|
| H1 | `llms.title`, else the website title of the site language (`websiteTitle`), else the root page title |
| Blockquote | `llms.summary`, else the SEO description (`pages.description`) of the root page; omitted if both are empty |
| Free text | `llms.details` (RTE). Headings become bold lines, because the spec allows no headings in this part. `t3://` links are resolved (pages → page link with `llms.pageType`, files → public URL, email, phone, external URL) |
| H2 sections | Menu below the root page: each top-level page with subpages is its own section, its subtree is a nested list. Top-level pages without subpages are collected under "More pages" / "Weitere Seiten" (`Resources/Private/Language/locallang.xlf`) |
| Notes | `pages.description` (SEO), else `pages.abstract`, on one line and cut at about 150 characters. No note if both are empty, so filling in the SEO descriptions improves the file |
| `## Optional` | Pages from `llms.optionalPages` plus the sources added by listeners of `ModifyLlmsTxtSourcesEvent` (e.g. a site package's meta and footer navigation). The heading is the spec keyword and is not translated |

Menu rules: like a main navigation, i.e. no hidden or access-protected
pages (the file is built for an anonymous visitor), and no `nav_hide` or
`no_index` pages. Standard pages, external links and shortcuts are listed. A
shortcut links to its target page. Spacers are not listed, but their
subpages are. A URL is listed only once, so the typical top-level shortcut
to its own first subpage does not appear twice. Pages that appear in the
Optional section are left out of the menu sections. Translations follow the
site language's fallback type and the page's `l18n_cfg`.

## Settings (site set `taketool/llms`)

Add the set to a site (`dependencies` in `config/sites/<site>/config.yaml`)
or as a dependency of the site package's own set. The settings appear as the
category "llms.txt (AI agents)" in the core settings editor.

| Setting | Default | Effect |
|---|---|---|
| `llms.enable` | `true` | Serves the file. `false`: `/llms.txt` falls through to the normal 404 |
| `llms.title` | empty | H1 |
| `llms.summary` | empty | Blockquote |
| `llms.details` | empty | Free text, type `richtext` (see below) |
| `llms.levels` | `0` | Menu depth `1`–`5`. `0` = automatic: whatever a listener sets (e.g. the depth of the site package's main navigation), else 3 |
| `llms.excludePages` | empty | Comma-separated page uids, left out with their subtree |
| `llms.optional` | `true` | Outputs the `## Optional` section |
| `llms.optionalPages` | empty | Comma-separated page uids for the `## Optional` section |
| `llms.full.enable` | `false` | Serves `/llms-full.txt`, see "llms-full.txt" below. Needs the command or scheduler task |
| `llms.pageType` | `0` | `readonly`, for integrators: `typeNum` added to every page link as `?type=<n>`. `0` = normal page URL |

Settings are per site, not per language. `llms.pageType` is readonly,
so editors cannot change it in the settings editor. A site package
sets it in its own set's `settings.yaml`:

```yaml
llms.pageType: 1730
```

The linked page type must exist in TypoScript (e.g. a `PAGE` object with
reduced output). If it only reacts to the `type` query parameter, do not
add a `PageType` route decorator for it. The decorator turns
`?type=` into a path suffix that the condition no longer sees.

### Setting type `richtext`

`Classes/Settings/Type/RichtextType.php` registers the site setting type
`richtext`, with the same validation as `text` (the core interface is
`@internal`). Core's settings editor (Site Management → Settings) has no RTE
for it and shows the raw HTML in a plain field. A custom settings form can
render it with CKEditor. The value is HTML.

## Extension point: `ModifyLlmsTxtSourcesEvent`

`Taketool\Llms\Event\ModifyLlmsTxtSourcesEvent` is dispatched once per
build, before the menu is collected. Listeners get the site and the
language, and can change:

| Method | Default from |
|---|---|
| `getLevels()` / `setLevels(int)` | `llms.levels` (`0` = automatic; after the event, `0` becomes 3) |
| `getExcludedPages()` / `setExcludedPages(list<int>)` | `llms.excludePages` |
| `getOptionalSources()` / `setOptionalSources()` / `addOptionalSource(int $uid, bool $children)` | `llms.optionalPages`, each as the page itself (`children: false`). With `children: true`, the subpages of the page are listed instead, like a directory menu |

Example (a site package that takes the depth and the Optional section from
its own navigation settings):

```php
#[AsEventListener]
final class LlmsTxtSources
{
    public function __invoke(ModifyLlmsTxtSourcesEvent $event): void
    {
        $settings = $event->getSite()->getSettings();
        if ($event->getLevels() === 0) {
            $event->setLevels((int)$settings->get('page.theme.mainnavigation.levels', 3));
        }
        foreach (GeneralUtility::intExplode(',', (string)$settings->get('page.theme.meta.navigationValue', ''), true) as $uid) {
            $event->addOptionalSource($uid);
        }
    }
}
```

The result is cached (see below), so a listener runs only when the file is
rebuilt. All pages a listener adds as optional sources are tagged for
cache clearing.

## Route

`Classes/Middleware/LlmsTxtMiddleware.php` is registered in
`Configuration/RequestMiddlewares.php`, after
`typo3/cms-frontend/static-route-resolver` and before the page resolver. A
static route `llms.txt` in a site's `config.yaml` (`routes:`) therefore still
wins. It answers `GET`/`HEAD` on exactly `<language base path>/llms.txt`;
everything else passes through. The file is built by
`Classes/Generator/LlmsTxtBuilder.php`. `Classes/Converter/HtmlToMarkdown.php`
converts the RTE text.

Response headers:

- `Content-Type: text/plain; charset=utf-8`
- `X-Robots-Tag: noindex`
- `Cache-Control: public, max-age=3600`
- `ETag`. A request with a matching `If-None-Match` gets `304`. Weak ETags,
  as produced by nginx gzip, are accepted.

## Caching

The finished text is stored in the core `pages` cache, with the identifier
`llms_txt_<md5(site)>_<languageId>` and a lifetime of one day. A cache hit
does no database or menu work. Tags:

- `llms_txt`, `llms_txt_<md5(site)>`
- `pageId_<uid>` of every listed page, every shortcut target, every menu
  parent, every optional source, and the root page

Editing, hiding, moving or creating a page clears the `pageId_` tags of the
page and its parent page (core DataHandler), so the file is rebuilt on the
next request. Changes to `settings.yaml` or site sets need
`typo3 cache:flush`, as for all site settings. "Flush frontend caches" clears
the file too.

## Size

The file is kept below 50 KB (`LlmsTxtBuilder::MAX_BYTES`). If it gets
larger, the deepest menu level is dropped until it fits, and a notice is
logged. Build errors are logged, and the request then falls through to the
normal page handling (404) instead of a 500.

## llms-full.txt

With `llms.full.enable`, the site also serves `<language base>/llms-full.txt`:
the content of every page that `llms.txt` lists in its menu sections, as
Markdown in one file. Agents that have the context for it get the whole
site in one request and need not follow the links. `llms.txt` links to the
file as the first entry of `## Optional` ("Full text of all pages",
`Resources/Private/Language/locallang.xlf`), once the file exists.

### Structure

```
# <title>

> <summary>

<additional context>

## <page title>

Source: https://…/page?type=1730
Path: <parent> > <parent>

<page content; its headings start at ###>

## <next page>
…
```

The header is the same as in `llms.txt`. Pages follow in menu order, the
same pages and depth as the menu sections of `llms.txt`, each URL once.
Pages of the Optional section (imprint, privacy) are not included. External
links are not included. Pages without content (only an H1) are left out.

### Where the content comes from

`Classes/Generator/LlmsFullTxtBuilder.php` fetches each page by HTTP, using
the same URL that `llms.txt` links to: with `llms.pageType`, this is the
reduced page version. It converts the first `<main>` (else `<body>`)
with `HtmlToMarkdown::convertDocument()`:

- The first H1 is dropped, because the page title is already the `##`
  heading.
- H1/H2 become `###`, H3 becomes `####`, and so on. Inside lists, headings
  become bold text.
- Relative links are made absolute against the page URL. Anchors,
  `javascript:` and `data:` links are dropped.
- `nav`, forms, scripts, images, media and iframes are dropped.

The fetch is a normal frontend request, so the page has to be reachable
from the server under its site base URL, as an anonymous visitor
(user agent `TYPO3 llms-full.txt generator (taketool/llms)`). Basic auth in
front of the site, or a base URL that the server cannot resolve, makes
the fetches fail. HTTP status other than 200, timeouts (30 seconds) and
other errors are logged as warnings. The page is then left out of this
run and tried again on the next one.

The page list is collected in an explicitly anonymous context: live
workspace, no frontend or backend user, no hidden pages. This matters in
the CLI, where TYPO3 otherwise includes hidden pages.

### Generation: command and scheduler

Building the file means one HTTP request per page, which is too slow for a
visitor's request. The middleware only serves the stored file; it never
builds it. The command builds it:

```
vendor/bin/typo3 llms:generate                 # all sites with llms.full.enable, all languages
vendor/bin/typo3 llms:generate -s calden -l 0  # one site, one language
vendor/bin/typo3 llms:generate --force         # fetch every page again
```

For regular updates, create a scheduler task "Execute console commands"
with `llms:generate`, e.g. every 6 hours. Until the first run, `/llms-full.txt`
returns 404 and `llms.txt` has no link to it. The command prints the
number of pages per site and language: fetched, from cache, without
content, failed. It warns when pages failed.

Sites without `llms.enable` or `llms.full.enable` are skipped. If such a
site still has a file from earlier, the command deletes it.

### Caching

Each page's Markdown is stored in the core `pages` cache. The identifier is
`llms_page_<md5(url)>` and the lifetime is one day. The tags are
`llms_page` plus `pageId_<uid>` of the page and, for shortcuts, of the
target page. Editing a page or its content clears these tags (core
DataHandler, same as the page cache). The next run then fetches only the
changed pages and takes the others from the cache. In the test install,
52 pages took about 20 s fetched and 0.5 s from the cache. "Flush frontend
caches" clears all entries, so the next run fetches everything.

The assembled file is stored outside the caches, in
`var/llms/<site>-<languageId>.txt` (`Classes/Storage/FullTextStorage.php`).
It is written atomically (temporary file, then rename), so a visitor never
gets a half-written file. A cache flush does not delete it, so
`/llms-full.txt` keeps working between runs. The response headers are the
same as for `llms.txt` (ETag, 304, `Cache-Control: public, max-age=3600`).

### Size

The file is limited to 10 MB (`LlmsFullTxtBuilder::MAX_BYTES`). Pages that
would go beyond the limit are left out, and the command and the log say
so. The test site calden (52 pages) has about 180 KB per language.

### Languages

The command generates one file per enabled site language. Languages with
fallback get the fallback content, the same as the linked page shows.

## Possible next steps

- One Markdown file per page (`<page>.md`), which `llms.txt` could link to
  instead of the reduced HTML version.
- Fetching several pages in parallel (Guzzle pool) for large sites.
