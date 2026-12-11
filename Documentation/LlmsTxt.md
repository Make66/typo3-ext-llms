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

## Roadmap

`llms-full.txt`: the text of every listed page as Markdown in one file.
It would be built from the linked page version (`llms.pageType`) with
`HtmlToMarkdown`. Building it is too slow for a request, so it would be
generated by a CLI command or scheduler task and only served by the
middleware. A possible variant is one Markdown file per page (`<page>.md`),
which `llms.txt` could then link to.
