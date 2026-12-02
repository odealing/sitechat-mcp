<?php
if (!defined('ABSPATH')) exit;

add_action('scmcp_register_tools', function () {

  // ── Media ──
  scmcp_tool(['name' => 'media_list', 'title' => 'List media files', 'cap' => 'upload_files',
    'desc' => 'List/search the media library. Filter by type (image, video, audio, application), search, or only images missing alt text.',
    'props' => ['search' => ['type' => 'string'], 'mime' => ['type' => 'string', 'description' => 'image, video, audio, application/pdf…'], 'missing_alt' => ['type' => 'boolean'],
                'attached_to' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'], 'page' => ['type' => 'integer']],
    'run' => function ($a) {
      $q = ['post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => scmcp_per_page($a, 30), 'paged' => max(1, scmcp_int($a, 'page', 1)), 's' => scmcp_arg($a, 'search', '')];
      if (!empty($a['mime'])) $q['post_mime_type'] = $a['mime'];
      if (!empty($a['attached_to'])) $q['post_parent'] = (int)$a['attached_to'];
      if (scmcp_bool($a, 'missing_alt')) { $q['post_mime_type'] = 'image'; $q['meta_query'] = ['relation' => 'OR', ['key' => '_wp_attachment_image_alt', 'compare' => 'NOT EXISTS'], ['key' => '_wp_attachment_image_alt', 'value' => '']]; }
      $wq = new WP_Query($q);
      return ['total' => (int)$wq->found_posts, 'items' => array_map(function ($p) { return scmcp_media_summary($p->ID); }, $wq->posts)];
    }]);

  scmcp_tool(['name' => 'media_upload', 'title' => 'Upload media', 'cap' => 'upload_files', 'mode' => 'write',
    'desc' => 'Add an image or file to the media library from a direct public URL (url; must be the image file itself, not a web page) or base64 data (base64 + filename). Optionally set title, alt text, caption, attach it to a post (post_id) and make it that post\'s featured image (set_featured). The same URL is not imported twice. To put the image inside the post text, use the returned url in an <img> tag (or let post_create/post_update import images automatically).',
    'props' => ['url' => ['type' => 'string'], 'base64' => ['type' => 'string', 'description' => 'File contents, base64 (max ~15 MB)'], 'filename' => ['type' => 'string'],
                'title' => ['type' => 'string'], 'alt' => ['type' => 'string'], 'caption' => ['type' => 'string'], 'post_id' => ['type' => 'integer'], 'set_featured' => ['type' => 'boolean']],
    'run' => function ($a) {
      scmcp_admin_includes();
      $pid = scmcp_int($a, 'post_id');
      if ($pid && !get_post($pid)) scmcp_fail("Post $pid not found.");
      if ($pid && !current_user_can('edit_post', $pid)) scmcp_fail("Not allowed to edit post $pid.");
      if (!empty($a['url'])) $id = scmcp_sideload($a['url'], $pid, scmcp_arg($a, 'title', ''), scmcp_arg($a, 'alt', ''));
      elseif (!empty($a['base64'])) {
        $name = sanitize_file_name(scmcp_arg($a, 'filename', 'upload.bin'));
        $data = base64_decode(preg_replace('#\s+#', '', preg_replace('#^data:[^;]+;base64,#', '', $a['base64'])), true);
        if ($data === false || $data === '') scmcp_fail('base64 is not valid');
        if (!pathinfo($name, PATHINFO_EXTENSION) && ($fi = function_exists('finfo_open') ? finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $data) : '') && ($e = scmcp_ext_for_mime($fi))) $name .= '.' . $e;
        $up = wp_upload_bits($name, null, $data);
        if (!empty($up['error'])) scmcp_fail($up['error']);
        $type = wp_check_filetype($up['file']);
        if (empty($type['type'])) { @unlink($up['file']); scmcp_fail('This file type is not allowed by WordPress'); }
        $id = scmcp_wp(wp_insert_attachment(['post_mime_type' => $type['type'], 'post_title' => scmcp_arg($a, 'title', preg_replace('/\.[^.]+$/', '', $name)), 'post_status' => 'inherit'], $up['file'], $pid, true));
        wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $up['file']));
        if (!empty($a['alt'])) update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($a['alt']));
      } else scmcp_fail('Provide url or base64');
      if (!empty($a['caption'])) wp_update_post(['ID' => $id, 'post_excerpt' => $a['caption']]);
      if (!empty($a['url']) && scmcp_arg($a, 'title')) wp_update_post(['ID' => $id, 'post_title' => $a['title']]);
      if ($pid && scmcp_bool($a, 'set_featured')) scmcp_set_featured($pid, $id);
      elseif (scmcp_bool($a, 'set_featured')) scmcp_fail('set_featured needs post_id (the image was uploaded as media ' . $id . ').');
      return scmcp_media_summary($id);
    }]);

  scmcp_tool(['name' => 'media_update', 'title' => 'Edit media details', 'cap' => 'upload_files', 'mode' => 'write', 'req' => ['id'],
    'desc' => 'Update a media file\'s title, alt text, caption or description.',
    'props' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'alt' => ['type' => 'string'], 'caption' => ['type' => 'string'], 'description' => ['type' => 'string']],
    'run' => function ($a) {
      $id = (int)$a['id'];
      if (!scmcp_media_summary($id) || !current_user_can('edit_post', $id)) scmcp_fail('Media not found or not editable');
      $u = array_filter(['ID' => $id, 'post_title' => $a['title'] ?? null, 'post_excerpt' => $a['caption'] ?? null, 'post_content' => $a['description'] ?? null], function ($v) { return $v !== null; });
      if (count($u) > 1) wp_update_post(wp_slash($u));
      if (array_key_exists('alt', $a)) update_post_meta($id, '_wp_attachment_image_alt', sanitize_text_field($a['alt']));
      return scmcp_media_summary($id);
    }]);

  scmcp_tool(['name' => 'media_bulk_alt', 'title' => 'Set alt text on many images', 'cap' => 'upload_files', 'mode' => 'write', 'req' => ['items'],
    'desc' => 'Set alt text for many images at once: items=[{id, alt}]. Use media_list with missing_alt=true first to find them.',
    'props' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'alt' => ['type' => 'string']], 'required' => ['id', 'alt']]]],
    'run' => function ($a) { $n = 0; foreach ((array)$a['items'] as $i) { if (!empty($i['id']) && current_user_can('edit_post', (int)$i['id'])) { update_post_meta((int)$i['id'], '_wp_attachment_image_alt', sanitize_text_field($i['alt'])); $n++; } } return ['updated' => $n]; }]);

  scmcp_tool(['name' => 'media_delete', 'title' => 'Delete media', 'cap' => 'delete_posts', 'mode' => 'danger', 'gate' => 'allow_delete', 'req' => ['id'],
    'desc' => 'Permanently delete a media file (and its resized copies) from the server. Pages using it will show a broken image.',
    'props' => ['id' => ['type' => 'integer']],
    'run' => function ($a) { $m = scmcp_media_summary((int)$a['id']); if (!$m || !current_user_can('delete_post', $m['id'])) scmcp_fail('Media not found or not deletable'); wp_delete_attachment($m['id'], true); return ['deleted' => $m['title'], 'url' => $m['url']]; }]);

  // ── Users ──
  scmcp_tool(['name' => 'users_list', 'title' => 'List users', 'cap' => 'list_users',
    'desc' => 'List users with role, email, registration date and post count. Filter by role or search.',
    'props' => ['role' => ['type' => 'string'], 'search' => ['type' => 'string'], 'per_page' => ['type' => 'integer']],
    'run' => function ($a) {
      $q = ['number' => scmcp_per_page($a, 50), 'orderby' => 'registered', 'order' => 'DESC'];
      if (!empty($a['role'])) $q['role'] = $a['role'];
      if (!empty($a['search'])) $q['search'] = '*' . $a['search'] . '*';
      return array_map(function ($u) { return ['id' => $u->ID, 'login' => $u->user_login, 'name' => $u->display_name, 'email' => $u->user_email, 'roles' => $u->roles, 'registered' => $u->user_registered, 'posts' => (int)count_user_posts($u->ID)]; }, get_users($q));
    }]);

  scmcp_tool(['name' => 'user_save', 'title' => 'Create or update a user', 'cap' => 'create_users', 'mode' => 'danger', 'gate' => 'allow_users',
    'desc' => 'Create a user (no id: needs email; username optional) or update one (id): name, email, role, website, bio. New users get a WordPress "set your password" email unless send_email=false. Making someone an Administrator gives them full control.',
    'props' => ['id' => ['type' => 'integer'], 'email' => ['type' => 'string'], 'username' => ['type' => 'string'], 'first_name' => ['type' => 'string'], 'last_name' => ['type' => 'string'], 'display_name' => ['type' => 'string'],
                'role' => ['type' => 'string', 'description' => 'subscriber, contributor, author, editor, administrator, shop_manager, customer…'], 'website' => ['type' => 'string'], 'bio' => ['type' => 'string'], 'send_email' => ['type' => 'boolean']],
    'run' => function ($a) {
      scmcp_admin_includes();
      $d = array_filter(['user_email' => $a['email'] ?? null, 'first_name' => $a['first_name'] ?? null, 'last_name' => $a['last_name'] ?? null, 'display_name' => $a['display_name'] ?? null, 'role' => $a['role'] ?? null, 'user_url' => $a['website'] ?? null, 'description' => $a['bio'] ?? null], function ($v) { return $v !== null; });
      if (!empty($d['role']) && !get_role($d['role'])) scmcp_fail('Unknown role: ' . $d['role']);
      if (!empty($a['id'])) {
        if (!current_user_can('edit_user', (int)$a['id'])) scmcp_fail('Not allowed to edit this user');
        $d['ID'] = (int)$a['id']; $id = scmcp_wp(wp_update_user($d));
      } else {
        if (empty($d['user_email'])) scmcp_fail('email is required');
        $d['user_login'] = sanitize_user(scmcp_arg($a, 'username', strstr($d['user_email'], '@', true)), true);
        if (username_exists($d['user_login'])) $d['user_login'] .= wp_rand(100, 999);
        $d['user_pass'] = wp_generate_password(24, true, true);
        $id = scmcp_wp(wp_insert_user($d));
        if (scmcp_bool($a, 'send_email', true)) wp_new_user_notification($id, null, 'user');
      }
      $u = get_userdata($id);
      return ['id' => $id, 'login' => $u->user_login, 'email' => $u->user_email, 'roles' => $u->roles];
    }]);

  scmcp_tool(['name' => 'user_delete', 'title' => 'Delete a user', 'cap' => 'delete_users', 'mode' => 'danger', 'gate' => 'allow_users', 'req' => ['id'],
    'desc' => 'Delete a user. Pass reassign_to (user ID) to keep their posts; otherwise their posts are deleted too.',
    'props' => ['id' => ['type' => 'integer'], 'reassign_to' => ['type' => 'integer']],
    'run' => function ($a) {
      scmcp_admin_includes();
      $id = (int)$a['id'];
      if ($id === get_current_user_id()) scmcp_fail('You cannot delete the account this connection is using');
      $u = get_userdata($id); if (!$u) scmcp_fail('User not found');
      if (!wp_delete_user($id, scmcp_int($a, 'reassign_to') ?: null)) scmcp_fail('Could not delete');
      return ['deleted' => $u->user_login, 'posts_reassigned_to' => scmcp_int($a, 'reassign_to') ?: null];
    }]);

  // ── Menus ──
  scmcp_tool(['name' => 'menus_list', 'title' => 'List navigation menus', 'cap' => 'edit_theme_options',
    'desc' => 'List classic navigation menus with their items, and which theme locations they are assigned to. (Block themes: use rest_request on /wp/v2/navigation.)',
    'run' => function () {
      $loc = get_nav_menu_locations(); $reg = get_registered_nav_menus(); $out = ['locations' => [], 'menus' => []];
      foreach ($reg as $k => $label) $out['locations'][] = ['location' => $k, 'label' => $label, 'menu_id' => $loc[$k] ?? null];
      foreach (wp_get_nav_menus() as $m) {
        $items = array_map(function ($i) { return ['item_id' => $i->ID, 'title' => $i->title, 'url' => $i->url, 'type' => $i->type, 'object' => $i->object, 'object_id' => (int)$i->object_id, 'parent_item' => (int)$i->menu_item_parent, 'order' => $i->menu_order]; }, (array)wp_get_nav_menu_items($m->term_id));
        $out['menus'][] = ['id' => $m->term_id, 'name' => $m->name, 'items' => $items];
      }
      return $out;
    }]);

  scmcp_tool(['name' => 'menu_save', 'title' => 'Create menu / assign location', 'cap' => 'edit_theme_options', 'mode' => 'write',
    'desc' => 'Create a menu (name), rename one (id + name), and/or assign it to a theme location (location).',
    'props' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'location' => ['type' => 'string']],
    'run' => function ($a) {
      $id = scmcp_int($a, 'id');
      if (!$id) { if (empty($a['name'])) scmcp_fail('name required'); $id = scmcp_wp(wp_create_nav_menu($a['name'])); }
      elseif (!empty($a['name'])) wp_update_nav_menu_object($id, ['menu-name' => $a['name']]);
      if (!empty($a['location'])) { $l = get_theme_mod('nav_menu_locations', []); $l[$a['location']] = $id; set_theme_mod('nav_menu_locations', $l); }
      return ['menu_id' => $id];
    }]);

  scmcp_tool(['name' => 'menu_item_save', 'title' => 'Add/edit/remove menu item', 'cap' => 'edit_theme_options', 'mode' => 'write', 'req' => ['menu_id'],
    'desc' => 'Add a menu item (link to a post/page by object_id, a category by term_id, or a custom url), edit one (item_id), or remove one (item_id + remove=true).',
    'props' => ['menu_id' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'], 'remove' => ['type' => 'boolean'], 'title' => ['type' => 'string'], 'url' => ['type' => 'string'],
                'object_id' => ['type' => 'integer', 'description' => 'Post/page ID'], 'term_id' => ['type' => 'integer', 'description' => 'Category ID'], 'parent_item' => ['type' => 'integer'], 'position' => ['type' => 'integer']],
    'run' => function ($a) {
      $menu = (int)$a['menu_id']; $item = scmcp_int($a, 'item_id');
      if ($item && scmcp_bool($a, 'remove')) { wp_delete_post($item, true); return ['removed' => $item]; }
      $d = ['menu-item-status' => 'publish'];
      if (isset($a['title'])) $d['menu-item-title'] = $a['title'];
      if (!empty($a['object_id'])) { $p = get_post((int)$a['object_id']); if (!$p) scmcp_fail('Post not found'); $d += ['menu-item-type' => 'post_type', 'menu-item-object' => $p->post_type, 'menu-item-object-id' => $p->ID]; }
      elseif (!empty($a['term_id'])) { $t = get_term((int)$a['term_id']); if (!$t || is_wp_error($t)) scmcp_fail('Term not found'); $d += ['menu-item-type' => 'taxonomy', 'menu-item-object' => $t->taxonomy, 'menu-item-object-id' => $t->term_id]; }
      elseif (!empty($a['url'])) $d += ['menu-item-type' => 'custom', 'menu-item-url' => esc_url_raw($a['url'])];
      elseif (!$item) scmcp_fail('Give object_id, term_id or url');
      if (isset($a['parent_item'])) $d['menu-item-parent-id'] = (int)$a['parent_item'];
      if (isset($a['position'])) $d['menu-item-position'] = (int)$a['position'];
      if ($item) { // keep existing values for fields not provided
        $cur = wp_setup_nav_menu_item(get_post($item));
        $d += ['menu-item-title' => $cur->title, 'menu-item-type' => $cur->type, 'menu-item-object' => $cur->object, 'menu-item-object-id' => $cur->object_id, 'menu-item-url' => $cur->url, 'menu-item-parent-id' => $cur->menu_item_parent, 'menu-item-position' => $cur->menu_order];
      }
      $id = scmcp_wp(wp_update_nav_menu_item($menu, $item, $d));
      return ['item_id' => $id];
    }]);
});
