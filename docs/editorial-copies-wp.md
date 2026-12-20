# Copying YOOtheme blocks in WordPress

The WordPress pilot 0.26.1-beta.1 adds an optional Editor permission, also available to Advanced users. Select **Duplicar panells i files** and Builder inspection. Preserve the intended publication mode and content IDs. Existing grants are unchanged. Reconnect via OAuth after changing permissions.

Use `access__me` to confirm that `template/copy-blocks` is allowed. Call `template__element-list` for the post ID, path and layout ETag. Send this example to `changes__create` with the actual target and ETag.

```json
{
  "tool": "template/copy-blocks",
  "arguments": {
    "post_id": 123,
    "if_match": "current-layout-etag",
    "path": "root>section[0]>row[2]",
    "copies": [
      {"meta":"Session 4","title":"Fourth session","link":"/four"},
      {"meta":"Session 5","title":"Fifth session","images":["wp-content/uploads/5.jpg"]}
    ]
  }
}
```

Choose one static panel or a row with one panel and optional image elements. Supply 1–12 overrides in display order. Each copy starts from the original. Plain text fields are title, meta, content and link_text. Replacing content replaces its full markup. Use HTTPS or a site path for link. Use image for the panel and images for separate image elements in tree order. Use existing raster files in wp-content/uploads. Verify the files and destinations separately.

Review the structured diff in `changes__preview`. Pay particular attention to inherited links, images and omitted_html. Standalone HTML elements are skipped, including embedded widgets. This preview does not render the page. In supervised mode submit, obtain separate administrator approval, preview again and confirm before applying. A single write covers all copies. Use `changes__revert` on that change for an inverse proposal while the resulting ETag is current. Later edits require a fresh review.

Run `php docker/test-editorial-copies.php` and the client-access, client-panel, editorial and OAuth tests before deploying.
