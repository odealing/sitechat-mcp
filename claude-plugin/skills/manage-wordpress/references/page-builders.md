# Page builders

Every page builder is read and edited through the same tools, whatever builder made the page: Elementor, WPBakery / Visual Composer, Divi 4, Beaver Builder, Bricks, Oxygen (text only), Avada / Fusion, and the block editor.

## Read first

1. `builder_status` with `id` tells you which builder a page uses. Without `id` it lists the builders installed and how many pages use each.
2. `builder_get` with `id` returns the outline. Each row has:
   - `id`: Elementor `3f2a9c1`, Bricks `abcdef`, Beaver node id, shortcode path `s:0.1.2`, block path `b:0.1`
   - `type`: heading, text-editor, button, vc_column_text, et_pb_text, core/paragraph…
   - `depth`
   - `texts`: setting path → current text
   - Use `view: "texts"` for full texts, or `element` with `view: "element"` for every setting of one element (colors, spacing, typography).
3. Path ids (`s:` / `b:`) change after structural edits. Read the page again after adding, moving or removing anything.

## Change text, links, images, styles: `builder_update`

`set` is `{ "path": value }`, using the paths from `texts` or from the element view.

| Builder | Example |
|---|---|
| Elementor heading | `{"title": "New headline", "header_size": "h2", "title_color": "#7C3AED"}` |
| Elementor button | `{"text": "Book a call", "link.url": "https://…/book/"}` |
| Elementor image | `{"image.url": "https://…/hero.jpg", "image.id": 123}` |
| Elementor page settings | element `"page"`, `{"hide_title": "yes"}` |
| WPBakery / Divi / Avada | `{"content": "<p>New paragraph</p>"}` or `{"attrs.title": "…"}`, `{"attrs.button_url": "…"}` |
| Bricks | `{"text": "…"}`, `{"link.url": "…"}`, `{"tag": "h2"}` |
| Beaver Builder | `{"heading": "…"}`, `{"text": "<p>…</p>"}` |
| Block editor | `{"html": "<p>…</p>"}` (leaf blocks only) or `{"attrs.level": 3}` |

To swap an image, upload it first with `media_upload`, then set both the URL and the media id.

## Add content: `builder_add_section`

- `widgets` is a list. Each widget has a type: `heading` (text, level), `text` (html), `image` (url or media_id, alt), `button` (text, url), `html`, `spacer` (height), `divider`, `video` (url), `shortcode` (code).
- `position` is start, end, before or after (with `element`). It builds a native section: an Elementor section or container, a Bricks section, a WPBakery row, a Divi section, an Avada container, or blocks.
- For an empty page, pass `builder` ("elementor", "bricks", "wpbakery", "divi", "avada", "gutenberg").
- Switching a page that already has content to another builder needs `convert: true` and the user's confirmation.
- Beaver Builder and Oxygen sections cannot be created this way. Use a saved template (`builder_template_apply`) or ask the user to add the section in that builder's editor; then edit its text here.

## Structure: `builder_element`

- Actions: `move_up`, `move_down`, `duplicate`, `hide`, `show`, `remove`.
- `remove` needs confirmation.
- Hide/show works for Elementor, WPBakery, Divi and Beaver Builder.

## Bulk text: `builder_replace_text`

- Use it for a phone number, price, company name or URL across one page (`id`), several (`ids`) or every page (`all: true`).
- It edits inside the builder data safely, so never use the generic `content_search_replace` on builder pages.
- It previews by default. Show the preview, then run with `dry_run: false`; more than one page also needs `confirm: true`.

## Templates

- `builder_templates` lists the Elementor library, Bricks, Beaver, Divi, Avada, WPBakery saved templates and synced patterns.
- `builder_template_apply` modes:
  - append (default)
  - prepend
  - replace (needs confirmation)
- `builder_template_save` saves a page as a template.

## Site-wide design

- `builder_styles_get` reads the global colors and fonts: Elementor Site Settings, Bricks palette, Divi theme options, or block-theme Global Styles.
- `builder_styles_update` changes them for every page and needs confirmation. It returns `previous_values`; keep them so you can undo.
- Elementor system colors are `system_colors.0` (Primary), `.1` (Secondary), `.2` (Text) and `.3` (Accent). Each one has a `.color` field.

## Safety net and checking

- Every builder change saves a backup first, keeping the last 5 per page.
- To undo, use `builder_backups` to list them and `builder_restore` to bring one back (confirm).
- After visual changes:
  - `builder_regenerate_css` (when a page looks unstyled)
  - `cache_purge`
  - `page_check` with `id` to confirm the live page shows the new headings and text
