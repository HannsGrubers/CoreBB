<?php
require_once __DIR__ . '/../helpers/knowledge_base_helpers.php';
require_once __DIR__ . '/../helpers/admin_log_helpers.php';
/*                        ''~``
                         ( o o )
 +------------------.oooO--(_)--Oooo.--------------------+
 |                        CoreBB                         |
 |        Developed by -Prismatic- / HannsGruber         |
 |                Copyright (c) 2005 - 2026              |
 |                  All Rights Reserved.                 |
 |                    .oooO                              |
 |                    (   )   Oooo.                      |
 +---------------------\ (----(   )----------------------+
                        \_)    ) /
                              (_/

 +-------------------------------------------------------+
 |  admin_boards_view_model.php  - Admin board/category  |
 |  management models.                                   |
 +-------------------------------------------------------+*/

if (!defined('COREBB_ADMIN_BOARDS_LOADED')) {
    define('COREBB_ADMIN_BOARDS_LOADED', true);
}

require_once __DIR__ . '/../helpers/admin_helpers.php';
require_once __DIR__ . '/../helpers/performance_helpers.php';
require_once __DIR__ . '/../helpers/moderation_helpers.php';
require_once __DIR__ . '/../helpers/private_board_helpers.php';

/**
 * Usage: Ensure required database structures exist before this admin page runs.
 *
 * @return void No return value.
 */
function corebb_admin_boards_ensure_schema(): void
{
    corebb_private_ensure_schema();
    corebb_perf_add_column_if_missing('boards', 'default_open', 'TINYINT(1) NOT NULL DEFAULT 0');
}

/**
 * Usage: Load categories and boards in display order for the board manager.
 *
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_boards_structure(): array
{
    corebb_admin_boards_ensure_schema();
    $categories = [];
    foreach (db_all('SELECT * FROM boards ORDER BY position ASC, id ASC') as $cat) {
        $catId = (int)($cat['id'] ?? 0);
        if ($catId <= 0) { continue; }
        $categories[$catId] = [
            'id' => $catId,
            'parent_id' => (int)($cat['parent_id'] ?? 0),
            'name' => (string)($cat['name'] ?? ''),
            'private' => (int)($cat['private'] ?? 0),
            'secure_archive' => (int)($cat['secure_archive'] ?? 0),
            'default_open' => (int)($cat['default_open'] ?? 0),
            'position' => (int)($cat['position'] ?? 0),
            'boards' => [],
        ];
    }

    foreach (db_all('SELECT * FROM forums ORDER BY categoryid ASC, position ASC, id ASC') as $board) {
        $catId = (int)($board['categoryid'] ?? 0);
        if (!isset($categories[$catId])) {
            $categories[$catId] = [
                'id' => $catId,
                'name' => 'Unknown Category ' . $catId,
                'missing' => true,
                'private' => 0,
                'secure_archive' => 0,
                'default_open' => 0,
                'position' => 0,
                'boards' => [],
            ];
        }
        $categories[$catId]['boards'][] = [
            'id' => (int)($board['id'] ?? 0),
            'parent_id' => (int)($board['parent_id'] ?? 0),
            'name' => (string)($board['name'] ?? ''),
            'description' => (string)($board['description'] ?? ''),
            'board_type' => (string)($board['board_type'] ?? 'discussion'),
            'position' => (int)($board['position'] ?? 0),
            'categoryid' => $catId,
            'topiccount' => (int)($board['topiccount'] ?? 0),
            'postcount' => (int)($board['postcount'] ?? 0),
            'lastpstdate' => (string)($board['lastpstdate'] ?? ''),
            'private' => (int)($board['private'] ?? 0),
            'secure_archive' => (int)($board['secure_archive'] ?? 0),
            'effective_private' => corebb_private_board_is_effectively_private($board + ['category_private'=>$categories[$catId]['private']]),
            'effective_secure_archive' => corebb_secure_archive_board_is_effectively_locked($board + ['category_secure_archive'=>$categories[$catId]['secure_archive']]),
        ];
    }

    return array_values($categories);
}

/**
 * Usage: Add admin-only display controls to the board/category tree.
 * Referenced by: corebb_admin_boards_base() and post-action refreshes.
 *
 * @param array $viewer Current admin user row.
 * @return array<int, array<string, mixed>> Categories with link and control metadata.
 */
function corebb_admin_boards_structure_for_view(array $viewer): array
{
    $categories = corebb_tree_order(corebb_admin_boards_structure());
    $canManageSecureArchive = (int)($viewer['accesslevel'] ?? 0) >= 5;
    $categoriesById = array_column($categories,null,'id');
    $parentCategories = array_fill_keys(array_column($categories,'parent_id'),true);
    foreach ($categories as $catIndex => $category) {
        $categoryLocked = !empty($category['missing']) || (corebb_secure_archive_category_is_locked($category) && !$canManageSecureArchive);
        $prevCategory = $categoriesById[$category['previous_id']] ?? null;
        $nextCategory = $categoriesById[$category['next_id']] ?? null;
        $prevLocked = is_array($prevCategory) && !empty($prevCategory['secure_archive']) && !$canManageSecureArchive;
        $nextLocked = !empty($nextCategory['missing']) || (!empty($nextCategory['secure_archive']) && !$canManageSecureArchive);

        $categories[$catIndex]['can_move_up'] = $prevCategory && !$categoryLocked && !$prevLocked;
        $categories[$catIndex]['can_move_down'] = $nextCategory && !$categoryLocked && !$nextLocked;
        $categories[$catIndex]['up_id'] = $prevCategory['id'] ?? null;
        $categories[$catIndex]['down_id'] = $nextCategory['id'] ?? null;
        $categories[$catIndex]['effective_secure_archive'] = corebb_secure_archive_category_is_locked($category);
        $categories[$catIndex]['can_delete'] = !$categoryLocked && !$category['boards'] && !isset($parentCategories[$category['id']]);
        $categories[$catIndex]['can_add_board'] = !$categoryLocked;

        $boards = corebb_tree_order($category['boards'] ?? []);
        $categories[$catIndex]['boards'] = $boards;
        $boardsById = array_column($boards,null,'id');
        $parentBoards = array_fill_keys(array_column($boards,'parent_id'),true);
        $boardTotal = count($boards);
        $topicTotal = 0;
        $postTotal = 0;
        foreach ($boards as $boardIndex => $board) {
            $boardLocked = !empty($board['effective_secure_archive']) && !$canManageSecureArchive;
            $boardId = (int)($board['id'] ?? 0);
            $boardName = (string)($board['name'] ?? 'Board');
            $topicTotal += (int)($board['topiccount'] ?? 0);
            $postTotal += (int)($board['postcount'] ?? 0);

            $categories[$catIndex]['boards'][$boardIndex]['url'] = corebb_board_url($boardId, 1, $boardName);
            $before = $boardsById[$board['previous_id']] ?? null;
            $after = $boardsById[$board['next_id']] ?? null;
            $categories[$catIndex]['boards'][$boardIndex]['can_move_up'] = $before && !$boardLocked && ($canManageSecureArchive || empty($before['effective_secure_archive'])) && empty($category['missing']);
            $categories[$catIndex]['boards'][$boardIndex]['can_move_down'] = $after && !$boardLocked && ($canManageSecureArchive || empty($after['effective_secure_archive'])) && empty($category['missing']);
            $categories[$catIndex]['boards'][$boardIndex]['up_id'] = $before['id'] ?? null;
            $categories[$catIndex]['boards'][$boardIndex]['down_id'] = $after['id'] ?? null;
            $categories[$catIndex]['boards'][$boardIndex]['can_manage_access'] = !$boardLocked;
            $categories[$catIndex]['boards'][$boardIndex]['can_delete'] = !$boardLocked && !isset($parentBoards[$boardId]);
        }
        $categories[$catIndex]['board_count'] = $boardTotal;
        $categories[$catIndex]['topic_total'] = $topicTotal;
        $categories[$catIndex]['post_total'] = $postTotal;
    }

    return $categories;
}

/**
 * Usage: Build aggregate counts for the Manage Boards toolbar.
 * Referenced by: corebb_admin_boards_base().
 *
 * @param array<int, array<string, mixed>> $categories Category tree for display.
 * @return array<string, int> Counts shown above the board manager.
 */
function corebb_admin_boards_summary(array $categories): array
{
    $boardCount = 0;
    $topicCount = 0;
    $postCount = 0;
    foreach ($categories as $category) {
        $boardCount += (int)($category['board_count'] ?? count((array)($category['boards'] ?? [])));
        $topicCount += (int)($category['topic_total'] ?? 0);
        $postCount += (int)($category['post_total'] ?? 0);
    }
    return [
        'category_count' => count($categories),
        'board_count' => $boardCount,
        'topic_count' => $topicCount,
        'post_count' => $postCount,
    ];
}

/**
 * Usage: Create the shared model payload for admin board/category templates.
 * Referenced by: every model builder in this file.
 *
 * @param array $viewer Current admin user row.
 * @param string $mode Admin page mode.
 * @return array<string, mixed> Base template model.
 */
function corebb_admin_boards_base(array $viewer, string $mode = 'manage'): array
{
    $categories = corebb_admin_boards_structure_for_view($viewer);
    return [
        'viewer_accesslevel' => (int)($viewer['accesslevel'] ?? 0),
        'viewer' => $viewer,
        'can_manage_secure_archive' => ((int)($viewer['accesslevel'] ?? 0) >= 5),
        'mode' => $mode,
        'messages' => [],
        'categories' => $categories,
        'summary' => corebb_admin_boards_summary($categories),
    ];
}

/** Swap adjacent entries in the same order as the public index, including tied legacy positions. */
function corebb_admin_move_structure_item(bool $category, int $id, string $direction, ?int $expectedNeighbor, array $viewer): array
{
    if ($id <= 0 || !in_array($direction, ['up', 'down'], true)) {
        return [false, 'Choose a board or category and a valid direction.'];
    }
    if (!db_begin()) { return [false, 'Could not start the move.']; }
    try {
        $lock = corebb_db_connection()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $table = $category ? 'boards' : 'forums';
        $scope = '';
        $params = [];
        $admin = (int)$viewer['accesslevel'] >= 5;
        if (!$category) {
            $parentId = db_value('SELECT categoryid FROM forums WHERE id=?', [$id]);
            $parent = db_one('SELECT id,secure_archive FROM boards WHERE id=?' . $lock, [$parentId]);
            if (!$parent) { return [false, 'The board or its category is no longer available.']; }
            if (!$admin && $parent['secure_archive']) { return [false, corebb_secure_archive_denied_message()]; }
            $scope = ' WHERE categoryid=?';
            $params[] = $parentId;
        }
        $rows = db_all("SELECT * FROM $table$scope ORDER BY position,id" . $lock, $params);
        $byId = array_column($rows,null,'id');
        $parent = (int)($byId[$id]['parent_id'] ?? 0);
        $rows = array_values(array_filter($rows, static fn($r) => (int)($r['parent_id'] ?? 0) === $parent));
        $index = array_search($id, array_map('intval', array_column($rows, 'id')), true);
        if ($index === false) { return [false, 'The board structure changed. Review its current order.']; }
        $neighbor = $index + ($direction === 'up' ? -1 : 1);
        if (!isset($rows[$neighbor])) { return [false, 'This entry is already at the edge of its list.']; }
        if ($expectedNeighbor !== null && (int)$rows[$neighbor]['id'] !== $expectedNeighbor) {
            return [false, 'The order changed since you opened this page. Review it before moving again.'];
        }
        if (!$admin && ($rows[$index]['secure_archive'] || $rows[$neighbor]['secure_archive'])) {
            return [false, corebb_secure_archive_denied_message()];
        }
        if (!$admin && ($category ? !corebb_secure_archive_user_can_modify_category_id($id,(int)$viewer['accesslevel'])
            : !corebb_secure_archive_user_can_write_board_id($id,(int)$viewer['accesslevel']))) {
            return [false, corebb_secure_archive_denied_message()];
        }
        $name = $rows[$index]['name'];
        [$rows[$index], $rows[$neighbor]] = [$rows[$neighbor], $rows[$index]];
        foreach ($rows as $i => $row) {
            $position = $i + 1;
            if ((int)$row['position'] !== $position && !db_run("UPDATE $table SET position=? WHERE id=?", [$position, $row['id']])) {
                return [false, 'Could not save the new order. Please try again.'];
            }
        }
        if (!db_commit()) { return [false, 'Could not save the new order. Please try again.']; }
    } finally {
        if (corebb_db_connection()->inTransaction()) { db_rollback(); }
    }
    corebb_adminlog_viewer($viewer, 'Moved ' . ($category ? 'category' : 'board') . " #$id $direction");
    corebb_tree_reset();
    return [true, "Moved $name $direction."];
}

function corebb_admin_manage_boards_model(array $viewer, array $get, array $post): array
{
    if (!corebb_admin_can_access_tool($viewer, 'manage_boards')) {
        return ['errors'=>['You do not have access to Manage Boards.']];
    }
    $act = $get['act'] ?? 'manageboards';
    if (in_array($act, ['movebrd', 'movecat'], true) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $id = (int)($get['id'] ?? 0);
        if (!corebb_security_csrf_valid($post)) {
            return ['errors'=>['Your form expired. Reopen Manage Boards before making a move.']];
        }
        corebb_admin_boards_ensure_schema();
        $expected = isset($post['neighbor']) ? (int)$post['neighbor'] : null;
        [$ok,$notice] = corebb_admin_move_structure_item($act === 'movecat', $id, (string)($get['pos'] ?? ''), $expected, $viewer);
        return ['move_notice'=>[$ok ? 'messages' : 'errors', $notice], 'move_anchor'=>($act === 'movecat' ? 'category-' : 'board-') . $id];
    }
    $model = corebb_admin_boards_base($viewer);
    $model['can_view_stats'] = corebb_admin_can_access_tool($viewer, 'forum_statistics');
    if (is_string($get['msg'] ?? null) && $get['msg'] !== '') { $model['messages'][] = $get['msg']; }
    return $model;
}

/**
 * Usage: Build and process the add category admin page model.
 *
 * @param array $viewer Current admin user row.
 * @param array $get Query parameters from admin.php.
 * @param array $post Posted form data from admin.php.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_add_category_model(array $viewer, array $get, array $post): array
{
    $model = corebb_admin_boards_base($viewer, 'add_category');
    $model['parent_id'] = (int)($post['parent_id'] ?? $get['parent_id'] ?? 0);
    $model['catname'] = '';
    $model['private'] = 0;
    $model['secure_archive'] = 0;
    $model['default_open'] = 0;
    $model['step'] = 'form';

    $method = (string)($get['method'] ?? '');
    if ($method === 'post') {
        $catname = trim((string)($post['catname'] ?? ''));
        $isPrivate = (int)($post['RadioGroup1'] ?? 0) ? 1 : 0;
        $isSecureArchive = (int)($post['secure_archive'] ?? 0) ? 1 : 0;
        $defaultOpen = (int)($post['default_open'] ?? 0) ? 1 : 0;
        if ($isSecureArchive) {
            $isPrivate = 0;
        }
        $model['catname'] = $catname;
        $model['private'] = $isPrivate;
        $model['secure_archive'] = $isSecureArchive;
        $model['default_open'] = $defaultOpen;

        if ($isSecureArchive && (int)($viewer['accesslevel'] ?? 0) < 5) {
            $model['messages'][] = 'Only administrators can create Secure Archive categories.';
            $model['step'] = 'form';
            return $model;
        }

        if ($catname === '' || !corebb_text_is_simple_label($catname)) {
            $model['messages'][] = 'Sorry, you may only use letters, numbers, spaces, punctuation, and underscores in category names.';
            $model['step'] = 'form';
            return $model;
        }

        if (!isset($post['confirmed'])) {
            $model['step'] = 'confirm';
            return $model;
        }

        [$ok,$error] = corebb_tree_save('boards',0,$model['parent_id'],0,$viewer,
            static fn() => corebb_admin_add_category($catname,$isPrivate,$isSecureArchive,$defaultOpen));
        if ($ok) {
            {
                corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Added category: {$catname}");
            }
            $model['messages'][] = 'Category added successfully.';
            $model['step'] = 'done';
            $model['catname'] = '';
            $model['private'] = 0;
            $model['secure_archive'] = 0;
            $model['default_open'] = 0;
            $model['categories'] = corebb_admin_boards_structure_for_view($viewer);
        } else {
            $model['messages'][] = $error;
            $model['step'] = 'form';
        }
    }

    return $model;
}

/**
 * Usage: Build and process the delete category admin page model.
 *
 * @param array $viewer Current admin user row.
 * @param array $get Query parameters from admin.php.
 * @param array $post Posted form data from admin.php.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_delete_category_model(array $viewer, array $get, array $post): array
{
    $model = corebb_admin_boards_base($viewer, 'delete_category');
    $id = (int)($get['id'] ?? $post['id'] ?? 0);
    $method = (string)($get['method'] ?? '');
    $model['category'] = null;
    $model['board_count'] = 0;
    $model['deleted'] = false;

    if ($id <= 0) {
        $model['messages'][] = 'Unknown category.';
        return $model;
    }

    $cat = db_one('SELECT * FROM boards WHERE id = ? LIMIT 1', [$id]);
    if (!$cat) {
        $model['messages'][] = 'Unknown category.';
        return $model;
    }

    if (corebb_secure_archive_category_is_locked($cat) && (int)($viewer['accesslevel'] ?? 0) < 5) {
        $model['messages'][] = corebb_secure_archive_denied_message();
        return $model;
    }

    $boardCount = (int)db_value('SELECT COUNT(*) FROM forums WHERE categoryid = ?', [$id], 0);
    $model['category'] = [
        'id' => $id,
        'name' => (string)($cat['name'] ?? ''),
        'private' => (int)($cat['private'] ?? 0),
        'secure_archive' => (int)($cat['secure_archive'] ?? 0),
    ];
    $model['board_count'] = $boardCount;
    $model['has_subcategories'] = corebb_tree_has_children('boards',$id);

    if ($method === 'delete') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $model['messages'][] = 'Use the confirmation button to delete this category.';
            return $model;
        }
        if ($boardCount > 0 || $model['has_subcategories']) {
            $model['messages'][] = 'Move the boards and subcategories out of this category before deleting it.';
            return $model;
        }
        if (db_run('DELETE FROM boards WHERE id = ?', [$id])) {
            corebb_tree_reset();
            {
                corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Deleted category: {$id}");
            }
            $model['messages'][] = 'Category deleted.';
            $model['deleted'] = true;
            $model['categories'] = corebb_admin_boards_structure_for_view($viewer);
        } else {
            $model['messages'][] = 'Error deleting category: ' . db_error();
        }
    }

    return $model;
}

/**
 * Usage: Return option rows used by an admin form.
 *
 * @param int $excludeId Board id to omit from the option list.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_boards_forum_options(int $excludeId = 0): array
{
    $rows = [];
    $sql = 'SELECT id, name, categoryid FROM forums';
    $params = [];
    if ($excludeId > 0) {
        $sql .= ' WHERE id <> ?';
        $params[] = $excludeId;
    }
    $sql .= ' ORDER BY categoryid ASC, position ASC, id ASC';
    foreach (db_all($sql, $params) as $row) {
        $rows[] = [
            'id' => (int)($row['id'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'categoryid' => (int)($row['categoryid'] ?? 0),
        ];
    }
    return $rows;
}

/**
 * Usage: Build and process the modify category admin page model.
 *
 * @param array $viewer Current admin user row.
 * @param array $get Query parameters from admin.php.
 * @param array $post Posted form data from admin.php.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_modify_category_model(array $viewer, array $get, array $post): array
{
    $model = corebb_admin_boards_base($viewer, 'modify_category');
    $id = (int)($get['id'] ?? $post['boardid'] ?? 0);
    $model['category'] = null;
    $model['saved'] = false;

    if ($id <= 0) {
        $model['messages'][] = 'Unknown category.';
        return $model;
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($post['newcatname'])) {
        $name = trim((string)($post['newcatname'] ?? ''));
        $private = (int)($post['private'] ?? 0) ? 1 : 0;
        $secureArchive = (int)($post['secure_archive'] ?? 0) ? 1 : 0;
        $defaultOpen = (int)($post['default_open'] ?? 0) ? 1 : 0;
        if ($secureArchive) {
            $private = 0;
        }
        $currentCategory = corebb_secure_archive_category_row($id);
        if (!$currentCategory) {
            $model['messages'][] = 'Unknown category.';
        } elseif (((int)($currentCategory['secure_archive'] ?? 0) === 1 || $secureArchive === 1) && (int)($viewer['accesslevel'] ?? 0) < 5) {
            $model['messages'][] = corebb_secure_archive_denied_message();
        } elseif ($name === '') {
            $model['messages'][] = 'Category name may not be blank.';
        } elseif (!corebb_text_is_simple_label($name)) {
            $model['messages'][] = 'Sorry, you may only use letters, numbers, spaces, punctuation, and underscores in category names.';
        } else {
            [$ok,$error] = corebb_tree_save('boards',$id,(int)($post['parent_id'] ?? -1),0,$viewer,
                static fn() => db_run('UPDATE boards SET name=?,private=?,secure_archive=?,default_open=? WHERE id=?', [$name,$private,$secureArchive,$defaultOpen,$id]), $private);
            if ($ok) {
                $model['messages'][] = 'Category successfully updated.';
                $model['saved'] = true;
                {
                    corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Modified category: {$id}");
                }
            } else {
                $model['messages'][] = $error;
            }
        }
    }

    $cat = db_one('SELECT * FROM boards WHERE id = ? LIMIT 1', [$id]);
    if (!$cat) {
        $model['messages'][] = 'Unknown category.';
        return $model;
    }

    $boardCount = (int)db_value('SELECT COUNT(*) FROM forums WHERE categoryid = ?', [$id], 0);
    $model['category'] = [
        'id' => $id,
        'parent_id' => (int)($cat['parent_id'] ?? 0),
        'effective_secure_archive' => corebb_secure_archive_category_is_locked($cat),
        'name' => (string)($cat['name'] ?? ''),
        'private' => (int)($cat['private'] ?? 0),
        'secure_archive' => (int)($cat['secure_archive'] ?? 0),
        'default_open' => (int)($cat['default_open'] ?? 0),
        'board_count' => $boardCount,
    ];
    return $model;
}

/**
 * Usage: Build and process the add board admin page model.
 *
 * @param array $viewer Current admin user row.
 * @param array $get Query parameters from admin.php.
 * @param array $post Posted form data from admin.php.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_add_board_model(array $viewer, array $get, array $post): array
{
    $model = corebb_admin_boards_base($viewer, 'add_board');
    $catId = (int)($get['catid'] ?? $post['catid'] ?? 0);
    $model['location'] = $post['location'] ?? (isset($get['parent_id']) ? 'b' . (int)$get['parent_id'] : 'c' . $catId);
    $model['catid'] = $catId;
    $model['newboardname'] = '';
    $model['newboarddescription'] = '';
    $model['boardtimer'] = 30;
    $model['private'] = 0;
    $model['added'] = false;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($post['newboardname'])) {
        $name = trim((string)($post['newboardname'] ?? ''));
        $desc = trim((string)($post['newboarddescription'] ?? ''));
        $timer = max(0, min(999, (int)($post['boardtimer'] ?? 30)));
        $catId = (int)($post['catid'] ?? 0);
        $isPrivate = (int)($post['private'] ?? 0) ? 1 : 0;
        [$parent,$catId] = corebb_tree_location($post, $catId);
        $model['catid'] = $catId;
        $type = $post['board_type'] ?? 'discussion';
        if (!in_array($type, ['discussion', 'knowledge_base'], true) || !corebb_kb_prepare_schema()) {
            $model['messages'][] = 'Unable to prepare the board type. Check the database migration and try again.';
            return $model;
        }
        $model['board_type'] = $type;
        $model['newboardname'] = $name;
        $model['newboarddescription'] = $desc;
        $model['boardtimer'] = $timer;
        $model['private'] = $isPrivate;

        $cat = db_one('SELECT id, secure_archive FROM boards WHERE id = ? LIMIT 1', [$catId]);
        if (!$cat) {
            $model['messages'][] = 'Unknown category.';
        } elseif ((int)($cat['secure_archive'] ?? 0) === 1 && (int)($viewer['accesslevel'] ?? 0) < 5) {
            $model['messages'][] = corebb_secure_archive_denied_message();
        } elseif ($name === '') {
            $model['messages'][] = 'Board name may not be blank.';
        } else {
            [$ok,$error] = corebb_tree_save('forums',0,$parent,$catId,$viewer,
                static fn($category) => db_run('INSERT INTO forums (categoryid,name,description,edittimer,position,private,board_type) VALUES (?,?,?,?,0,?,?)',
                    [$category,$name,$desc,$timer,$isPrivate,$type]));
            if ($ok) {
                $model['messages'][] = 'Successfully added board.';
                $model['added'] = true;
                $model['newboardname'] = '';
                $model['newboarddescription'] = '';
                $model['boardtimer'] = 30;
                $model['private'] = 0;
                {
                    corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Added board: {$name}");
                }
            } else {
                $model['messages'][] = $error;
            }
        }
    }

    return $model;
}

/**
 * Usage: Build and process the modify board admin page model.
 *
 * @param array $viewer Current admin user row.
 * @param array $get Query parameters from admin.php.
 * @param array $post Posted form data from admin.php.
 * @return array Data prepared for the admin template or caller.
 */
function corebb_admin_modify_board_model(array $viewer, array $get, array $post): array
{
    $method = (string)($get['method'] ?? 'view');
    $id = (int)($get['id'] ?? $post['forumid'] ?? $post['editboardid'] ?? $post['sourceforumid'] ?? 0);
    $model = corebb_admin_boards_base($viewer, 'modify_board');
    $model['method'] = $method;
    $model['board'] = null;
    $model['target_boards'] = [];
    $model['access_users'] = [];
    $model['done'] = false;

    if ($method === 'move_delete') {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $model['messages'][] = 'Use the board deletion form to move contents and delete a board.';
            return $model;
        }
        $source = (int)($post['sourceforumid'] ?? 0);
        $target = (int)($post['targetboardid'] ?? 0);
        if (!corebb_secure_archive_user_can_write_board_id($source, (int)($viewer['accesslevel'] ?? 0)) || !corebb_secure_archive_user_can_write_board_id($target, (int)($viewer['accesslevel'] ?? 0))) {
            [$ok, $message] = [false, corebb_secure_archive_denied_message()];
        } else {
            [$ok, $message] = corebb_admin_move_board_contents_and_delete($source, $target);
        }
        $model['messages'][] = $message;
        $model['done'] = $ok;
        if ($ok ) {
            corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Moved contents from board {$source} to {$target} and deleted source board");
        }
        return $model;
    }

    if ($method === 'fulldelete' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($post['imsure'])) {
        $forumId = (int)($post['forumid'] ?? 0);
        if (!corebb_secure_archive_user_can_write_board_id($forumId, (int)($viewer['accesslevel'] ?? 0))) {
            [$ok, $message] = [false, corebb_secure_archive_denied_message()];
        } else {
            [$ok, $message] = corebb_admin_delete_board_full($forumId);
        }
        $model['messages'][] = $message;
        $model['done'] = $ok;
        if ($ok ) {
            corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Deleted board {$forumId}");
        }
        return $model;
    }

    if ($id <= 0) {
        $model['messages'][] = 'Unknown board.';
        return $model;
    }

    if ($method === 'edit' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($post['newboardname'])) {
        $name = trim((string)($post['newboardname'] ?? ''));
        $desc = trim((string)($post['newboarddesc'] ?? ''));
        $timer = max(0, min(999, (int)($post['boardtimer'] ?? 30)));
        $existingBoard = corebb_private_board_row($id);
        $type = $post['board_type'] ?? ($existingBoard['board_type'] ?? 'discussion');
        if (!in_array($type, ['discussion', 'knowledge_base'], true) || !corebb_kb_prepare_schema()) {
            $model['messages'][] = 'Unable to prepare the board type. Check the database migration and try again.';
            return $model;
        }
        $newCatId = (int)($post['categoryid'] ?? 0);
        $previousParent = $newCatId === (int)($existingBoard['categoryid'] ?? 0) ? (int)($existingBoard['parent_id'] ?? 0) : 0;
        [$parent,$newCatId] = corebb_tree_location($post, $newCatId, $previousParent);
        $isPrivate = (int)($post['private'] ?? 0) ? 1 : 0;
        $current = db_one('SELECT f.id, f.categoryid, f.secure_archive, b.secure_archive AS category_secure_archive FROM forums f LEFT JOIN boards b ON b.id = f.categoryid WHERE f.id = ? LIMIT 1', [$id]);
        if (!$current) {
            $model['messages'][] = 'Unknown board.';
        } elseif ($name === '') {
            $model['messages'][] = 'Board name may not be blank.';
        } elseif (!db_exists('SELECT id FROM boards WHERE id = ? LIMIT 1', [$newCatId])) {
            $model['messages'][] = 'Unknown category.';
        } elseif (corebb_secure_archive_board_is_effectively_locked($current) && (int)($viewer['accesslevel'] ?? 0) < 5) {
            $model['messages'][] = corebb_secure_archive_denied_message();
        } elseif (!corebb_secure_archive_user_can_modify_category_id($newCatId, (int)($viewer['accesslevel'] ?? 0))) {
            $model['messages'][] = corebb_secure_archive_denied_message();
        } else {
            [$ok,$error] = corebb_tree_save('forums',$id,$parent,$newCatId,$viewer,
                static fn($category) => db_run('UPDATE forums SET name=?,description=?,edittimer=?,categoryid=?,private=?,board_type=? WHERE id=?',
                    [$name,$desc,$timer,$category,$isPrivate,$type,$id]), $isPrivate);
            if ($ok) {
                $model['messages'][] = 'Successfully edited the board.';
                {
                    corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Modified board {$id}");
                }
            } else {
                $model['messages'][] = 'Error updating board: ' . db_error();
            }
        }
    }

    if ($method === 'access' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!corebb_secure_archive_user_can_write_board_id($id, (int)($viewer['accesslevel'] ?? 0))) {
            $model['messages'][] = corebb_secure_archive_denied_message();
        } else {
        $action = (string)($post['access_action'] ?? '');
        if ($action === 'add') {
            $grantUser = corebb_private_find_user_for_grant((string)($post['access_user'] ?? ''));
            if (!$grantUser) {
                $model['messages'][] = 'Unknown user. Enter an exact username or user ID.';
            } else {
                $grantUserId = (int)($grantUser['id'] ?? 0);
                if (corebb_private_add_board_grant($id, $grantUserId, (int)($viewer['id'] ?? 0))) {
                    $model['messages'][] = 'Private board access added for ' . (string)($grantUser['username'] ?? ('User ' . $grantUserId)) . '.';
                    {
                        corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Granted private board {$id} access to user {$grantUserId}");
                    }
                } else {
                    $model['messages'][] = 'Error adding private board access: ' . db_error();
                }
            }
        } elseif ($action === 'remove') {
            $grantUserId = (int)($post['userid'] ?? 0);
            if ($grantUserId > 0 && corebb_private_remove_board_grant($id, $grantUserId)) {
                $model['messages'][] = 'Private board access removed.';
                {
                    corebb_adminlog_entry((string)($viewer['username'] ?? ''), (int)($viewer['accesslevel'] ?? 0), "Removed private board {$id} access from user {$grantUserId}");
                }
            } else {
                $model['messages'][] = 'Error removing private board access: ' . db_error();
            }
        }
        }
    }

    $board = corebb_private_board_row($id);
    if (!$board) {
        $model['messages'][] = 'Unknown board.';
        return $model;
    }

    corebb_mod_ensure_schema();
    $topicCount = (int)db_value('SELECT COUNT(DISTINCT t.id) FROM topics t INNER JOIN posts p ON p.threadid = t.id AND p.is_deleted = 0 WHERE t.boardid = ? AND t.is_deleted = 0', [$id], 0);
    $postCount = (int)db_value('SELECT COUNT(*) FROM posts WHERE boardid = ? AND is_deleted = 0', [$id], 0);
    $model['location'] = !empty($board['parent_id']) ? 'b' . $board['parent_id'] : 'c' . $board['categoryid'];
    $model['board'] = [
        'board_type' => $board['board_type'] ?? 'discussion',
        'id' => $id,
        'name' => (string)($board['name'] ?? ''),
        'description' => (string)($board['description'] ?? ''),
        'categoryid' => (int)($board['categoryid'] ?? 0),
        'edittimer' => (int)($board['edittimer'] ?? 30),
        'private' => (int)($board['private'] ?? 0),
        'category_private' => (int)($board['category_private'] ?? 0),
        'category_secure_archive' => (int)($board['category_secure_archive'] ?? 0),
        'category_name' => (string)($board['category_name'] ?? ''),
        'secure_archive' => (int)($board['secure_archive'] ?? 0),
        'effective_private' => corebb_private_board_is_effectively_private($board) ? 1 : 0,
        'effective_secure_archive' => corebb_secure_archive_board_is_effectively_locked($board) ? 1 : 0,
        'can_modify_secure_archive' => corebb_secure_archive_user_can_write_board_row($board, (int)($viewer['accesslevel'] ?? 0)) ? 1 : 0,
        'topic_count' => $topicCount,
        'post_count' => $postCount,
    ];

    if ($method === 'delete') {
        $model['target_boards'] = corebb_admin_boards_forum_options($id);
    }
    if ($method === 'access') {
        $model['access_users'] = corebb_private_board_grants($id);
    }

    return $model;
}
