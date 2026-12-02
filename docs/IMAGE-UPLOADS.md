# Uploading images from ChatGPT and Claude

This explains how SiteChat MCP gets images, including AI-generated ones, from an AI assistant into a remote WordPress media library and into articles. It also covers what each client can and cannot do.

## The core problem

An AI assistant stores files it generates in its own sandbox, for example ChatGPT's `/mnt/data/generated-image.png`. That path exists only inside the assistant's environment. A remote MCP server can never read it, and SiteChat refuses it with the error `local_path_not_accessible`, which explains the alternatives.

MCP tool arguments are text that the model writes token by token. MCP (spec revisions up to 2026-07-28) has no way to send a file from the client to the server. A proposed extension, `io.modelcontextprotocol/files`, was published as an **experimental draft** in November 2026, and no client supports it yet. So a file can only reach the server in one of these ways:

1. The **client** turns the file into a temporary download URL (ChatGPT does this).
2. Something that can **run code with internet access** sends the bytes to an upload URL (Claude desktop or Claude Code via the SiteChat Claude plugin, agents, scripts).
3. The model **types the file out as base64**. This only works for small files and is unreliable; SiteChat requires a checksum to catch corruption.

## What works with each client

| Client | How images reach WordPress | SiteChat tool / field |
|---|---|---|
| **ChatGPT, developer-mode app (MCP)** | ChatGPT replaces file inputs listed in the tool's `_meta["openai/fileParams"]` with `{download_url, file_id, mime_type?, file_name?}`. The download URL is temporary. | `media_upload.file`, `publish_article.image_files` |
| **ChatGPT, Custom GPT (Actions)** | Up to 10 conversation files, including generated images, are sent in `openaiFileIdRefs` as `{name, id, mime_type, download_link}`. Each link is valid for about 5 minutes. | `uploadImages` operation; `runTool` with `openaiFileIdRefs` |
| **Claude desktop / Claude Code + SiteChat Claude plugin** | The local connector reads files from disk and sends them over a one-time upload link (HTTP PUT). | `site_upload_file`, `site_publish_article` |
| **Claude (claude.ai) remote connector** | No file passing to connectors. If code execution is on and **network egress** allows your site's domain, Claude can `curl` a file it created to an upload link. | `media_upload_link`, then `media_upload {upload_id}` |
| **Any agent or script with HTTP** | PUT the raw bytes, or POST `multipart/form-data` with field `file`, to a one-time upload link. | `media_upload_link`, then `media_upload` or `publish_article` |
| **Public or signed image URLs** | The server downloads the image itself. Signed or expiring URLs (S3, CloudFront, Azure SAS…) work while they are valid. | `url` in `media_upload` / `images[].url` |
| **Base64** | Small files only (default 8 MB). The `sha256` checksum is checked, and the whole image is decoded to catch truncated data. | `base64` + `sha256` |

Known limits on the client side:

- **ChatGPT developer-mode apps:** community reports say generated images sometimes arrive as a bare `/mnt/data/...` path without a download URL, and that the mobile app may send references without URLs. SiteChat answers both cases with a specific error (`local_path_not_accessible` / `file_ref_without_url`) that tells the assistant what to do next.
- **Expiring links:** ChatGPT links expire within minutes. An expired link returns `chatgpt_link_expired`, and the hint tells the AI to call again right away.
- **Claude:** Claude does not generate raster images itself. It can create images with code (charts, compositions, SVG rendered to PNG) in its sandbox.

## The pipeline (WordPress plugin)

```
source → fetch → validate → duplicate check → optimise → media library → post
```

1. **Sources** — any one of:
   - a URL
   - a ChatGPT file object (`download_url` or `download_link`)
   - an `upload_id`
   - base64 or a `data:` URI
   - an existing `media_id`

   Local paths are refused with an explanation.
2. **Fetch.** Downloads use WordPress's safe HTTP client, which blocks private and internal addresses. They send a browser-like user agent, follow up to 5 redirects and stop at the size limit. Uploads to links are streamed to disk with the same size cap.
3. **Validate.**
   - The type is detected from the **file contents**, not the extension.
   - HTML, SVG (which can carry scripts), PHP and JavaScript are always refused.
   - Images must be JPEG, PNG, GIF, WebP or AVIF, at most 40 megapixels.
   - The whole image is decoded, so truncated files are caught.
   - WordPress's own allowed-type list also applies.
4. **Duplicate check.** SHA-256 of the bytes, the ChatGPT `file_id`, or the same source URL: the existing media item is reused (`reused_existing: true`).
5. **Optimise.**
   - JPEG and PNG are converted to **WebP** only when the result is smaller.
   - Images are resized so the longest side is at most 2560 px.
   - Quality is 82.
   - Memory is checked first.
   - All of this can be changed in **Settings → SiteChat MCP → Controls → Media uploads**, or skipped per call with `optimize: false`.
6. **Media library.**
   - SEO file name from `filename`, then the title or alt text.
   - Title, alt text, caption and description.
   - Attached to `post_id`.
7. **Post.**
   - `set_featured` makes the image the featured image.
   - `insert` places it in the content: a `core/image` block for block content, a `<figure>` for classic content. Positions are `end`, `start`, `after_paragraph:N`, `after_heading:N`, or a `placeholder` such as `[[image:hero]]`.

### Upload links

`media_upload_link {filename, mime_type, size, sha256}` returns:

- `upload_url`: `…/wp-json/sitechat/v1/upload/<48-char token>`
- `upload_id`: `up_…`
- a ready-made `curl` command

How the link works:

- **Upload:** `PUT` the raw bytes, or `POST` multipart with field `file`.
- **Limits:** a link works **once**, expires after 15 minutes (configurable), and needs no other credentials.
- **Storage:** only a hash of the token is stored.
- **Checks:** the size and SHA-256 given when the link was created are checked on arrival.
- **Who can import:** only the WordPress user who created the link can import the upload, and only while they still have permission to upload files.

Files wait in `wp-content/uploads/sitechat-tmp/`, which is protected with `.htaccess` and has random file names. They are deleted after import, after a refusal, or when the link expires. Every upload appears in the **Activity** log as `(file upload)`.

### `publish_article`: the whole workflow in one call

```json
{
  "title": "A weekend in St. Louis",
  "content": "<h2>Why visit</h2><p>…</p>\n[[image:arch]]\n<h2>Food</h2><p>…</p>\n[[image:food]]",
  "status": "publish",
  "categories": ["Travel"], "tags": ["St. Louis"],
  "seo": {"title": "Weekend in St. Louis", "description": "Plan a perfect weekend…"},
  "image_files": ["<ChatGPT fills these in>"],
  "images": [
    {"file_index": 0, "featured": true, "alt": "Skyline at dusk", "filename": "st-louis-skyline"},
    {"file_index": 1, "key": "arch", "alt": "Gateway Arch", "caption": "The Arch"},
    {"url": "https://cdn.example.com/ravioli.jpg", "key": "food", "alt": "Toasted ravioli"}
  ]
}
```

1. The post is created (or, with `id`, updated) **as a draft**.
2. Every image is imported and placed. Leftover placeholders are removed, and outside `<img>` tags in the content are imported too.
3. The featured image is set (marked image, otherwise the first one). SEO is saved; with no SEO plugin, this becomes a warning and the description is used as the excerpt.
4. **Only then** is the requested status applied. If any image failed, the post **stays a draft** and `images_failed` explains each failure. Pass `on_image_error: "skip"` to publish without the failed images.

## Error codes

Every tool error is JSON: `{error, code, hint?, details?}`. Fatal PHP errors during a tool run, such as running out of memory, are returned as a normal tool error with code `server_fatal` and HTTP 200, not as a generic 500 "internal error".

| Code | Meaning |
|---|---|
| `local_path_not_accessible` | A sandbox or local path was sent; the hint lists the working alternatives. |
| `file_ref_without_url` | ChatGPT sent a file id without a download URL. |
| `chatgpt_link_expired` | The ChatGPT download link has expired; call again. |
| `no_source` / `multiple_sources` | Give exactly one source. |
| `unsupported_type` / `type_not_allowed` | The type isn't allowed (detected from the file contents). |
| `corrupt_image` / `bad_base64` / `checksum_mismatch` | The file is damaged; nothing was saved. |
| `file_too_large` / `image_too_big` / `base64_too_large` | Over the size, megapixel or base64 limit. |
| `upload_pending` / `upload_expired` / `upload_rejected` / `upload_used` / `upload_not_found` | Problems with the upload link's state. |
| `post_not_found` / `forbidden` / `post_id_required` / `placeholder_not_found` / `page_builder_page` | Problems with the target post, permissions or placement. |
| `server_fatal` | The server hit a PHP fatal error (memory or time limit); the message says which. |

Upload-link HTTP responses: `200` ok, `400` (`empty`, `size_mismatch`, `checksum_mismatch`, `upload_error`), `404` (`invalid_link`), `409` (`link_used`), `410` (`link_expired`), `413` (`file_too_large`), `503` (`disabled`).

## Security controls

- **Authentication:** connection keys or OAuth. Each connection's access level, module switches, IP allowlist, pause/revoke and rate limit all apply to media tools too.
- **Permissions:** `upload_files` is needed for every import, and `edit_post` to attach to or change a post. Publishing needs the post type's publish capability.
- **Upload links:** single use, short-lived, stored only as a hash, bound to the creating user, with a size cap and optional size and SHA-256 checks.
- **Downloads:** WordPress's safe HTTP client blocks private and internal addresses.
- **Content checks:** the type is detected from the file contents; HTML, SVG, PHP and JS are never accepted; images are fully decoded; there are megapixel and size limits.
- **Logging:** everything is recorded in the Activity log.

## Testing

`tests/real-wp/` runs against a **real WordPress** using SQLite, so no MySQL is needed:

```bash
tests/real-wp/setup.sh     # downloads WordPress, installs SiteChat, creates test images + a signed-link simulator
tests/real-wp/run.sh       # media (17) + upload pipeline (64) + Claude connector (8) checks
```

The ChatGPT paths are tested with a local endpoint that behaves like ChatGPT's temporary signed download links: valid link, expired link, and `file_id` reuse. They are not tested against ChatGPT itself. Test on a staging site before production.
