<?php
require_once __DIR__ . '/db.php';

/** Existing rows have no parent. Used by the updater and by Manage Boards on Git deployments. */
function corebb_tree_prepare_schema(): bool
{
    foreach (['boards','forums'] as $table) {
        if (db_run("SELECT parent_id FROM $table LIMIT 0")) { continue; }
        $mysql = corebb_db_connection()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $index = $mysql ? ", ADD INDEX idx_parent_position (parent_id, position)" : '';
        if (!db_run("ALTER TABLE $table ADD COLUMN parent_id INT NULL" . $index)
            && !db_run("SELECT parent_id FROM $table LIMIT 0")) { return false; }
    }
    corebb_tree_reset();
    return true;
}

/** Structural edits and access-list changes invalidate the request's directory snapshot. */
function corebb_tree_reset(): void
{
    unset($GLOBALS['corebb_tree_graph'], $GLOBALS['corebb_tree_access']);
}

/** Return ancestors nearest-first; a damaged chain must never become a public root. */
function corebb_tree_chain(array $rows, int $id): ?array
{
    $chain = [];
    while ($id > 0) {
        if (!isset($rows[$id]) || isset($chain[$id])) { return null; }
        $chain[$id] = $id;
        $id = (int)($rows[$id]['parent_id'] ?? 0);
    }
    return array_values($chain);
}

/** Read the hierarchy once per request; keep the original flat-board fast path on older installations. */
function corebb_tree_graph(): array
{
    static $connection = null;
    if ($connection !== corebb_db_connection()) {
        $connection = corebb_db_connection();
        corebb_tree_reset();
    }
    if (isset($GLOBALS['corebb_tree_graph'])) { return $GLOBALS['corebb_tree_graph']; }
    $nested = db_value('SELECT EXISTS(SELECT 1 FROM boards WHERE parent_id > 0) OR EXISTS(SELECT 1 FROM forums WHERE parent_id > 0)');
    if ($nested === null) {
        // During a partial migration, a surviving branch must not lose its access restrictions.
        foreach (['boards','forums'] as $table) {
            $found = db_value("SELECT EXISTS(SELECT 1 FROM $table WHERE parent_id > 0)");
            if ($found || ($found === null && !preg_match('/unknown column|no such column|no such table|doesn.t exist/i', db_error()))) {
                throw new RuntimeException('Cannot read the board hierarchy.');
            }
        }
    }
    if (!$nested) { return $GLOBALS['corebb_tree_graph'] = []; }
    $tree = [];
    foreach (['boards','forums'] as $table) {
        $rows = db_all("SELECT * FROM $table ORDER BY position,id");
        if (db_error() !== '') { throw new RuntimeException('Cannot read the board hierarchy.'); }
        $tree[$table] = array_column($rows, null, 'id');
    }
    return $GLOBALS['corebb_tree_graph'] = corebb_tree_permissions($tree);
}

/** Resolve access from the supplied rows, including snapshots locked for a structural edit. */
function corebb_tree_permissions(array $tree): array
{
    foreach ($tree['boards'] as $id => $row) {
        $chain = corebb_tree_chain($tree['boards'], $id);
        $tree['categories'][$id] = [
            'chain'=>$chain ?? [], 'invalid'=>$chain === null,
            'private'=>$chain === null, 'archive'=>$chain === null,
        ];
        foreach ($chain ?? [] as $ancestor) {
            foreach (['private'=>'private','secure_archive'=>'archive'] as $flag=>$key) {
                if (!empty($tree['boards'][$ancestor][$flag])) { $tree['categories'][$id][$key] = true; }
            }
        }
    }
    foreach ($tree['forums'] as $id=>$row) {
        $category = $tree['categories'][(int)$row['categoryid']] ?? null;
        $chain = corebb_tree_chain($tree['forums'], $id);
        $invalid = !$category || $category['invalid'] || !$chain;
        $required = [];
        $archive = $invalid || $category['archive'];
        foreach ($chain ?? [] as $ancestor) {
            $parent = $tree['forums'][$ancestor];
            if ($parent['categoryid'] != $row['categoryid']) { $invalid = true; }
            if (!empty($parent['private'])) { $required[] = $ancestor; }
            if (!empty($parent['secure_archive'])) { $archive = true; }
        }
        // Private categories grant entry per top-level board. Public sub-boards inherit that entry.
        if ($chain && !empty($category['private'])) { $required[] = end($chain); }
        $tree['access'][$id] = ['required'=>$required,'invalid'=>$invalid,'archive'=>$archive || $invalid];
    }
    return $tree;
}

/** Board IDs hidden by an inherited boundary. Only nested installations need this set. */
function corebb_tree_hidden(int $user): array
{
    $tree = corebb_tree_graph();
    if (!$tree) { return []; }
    if (isset($GLOBALS['corebb_tree_access'][$user])) { return $GLOBALS['corebb_tree_access'][$user]; }
    $grants = $user > 0 ? array_flip(db_column('SELECT boardid FROM private_board_access WHERE userid=?', [$user])) : [];
    $hidden = [];
    foreach ($tree['access'] ?? [] as $id=>$rule) {
        if ($rule['invalid'] || array_diff_key(array_flip($rule['required']), $grants)) { $hidden[$id] = true; }
    }
    return $GLOBALS['corebb_tree_access'][$user] = $hidden;
}

/** Depth-first display order. Existing order within each sibling list is retained. */
function corebb_tree_order(array $rows): array
{
    $groups = [];
    foreach ($rows as $row) { $groups[(int)($row['parent_id'] ?? 0)][] = $row; }
    $ordered = [];
    $walk = static function (int $parent, array $ancestors, string $prefix) use (&$walk, &$ordered, $groups) {
        $siblings = $groups[$parent] ?? [];
        foreach ($siblings as $index => $row) {
            $row['depth'] = count($ancestors);
            $row['ancestors'] = $ancestors;
            $row['previous_id'] = $siblings[$index - 1]['id'] ?? null;
            $row['next_id'] = $siblings[$index + 1]['id'] ?? null;
            $row['path_name'] = $prefix . $row['name'];
            $ordered[] = $row;
            if ((int)$row['id'] > 0) {
                $walk((int)$row['id'], [...$ancestors, (int)$row['id']], $row['path_name'] . ' › ');
            }
        }
    };
    $walk(0, [], '');
    return $ordered;
}

/** Immediate children for discussion and Knowledge Base landing pages. */
function corebb_tree_children(int $id, int $user, int $level): array
{
    $tree = corebb_tree_graph();
    $hidden = $level >= 5 ? [] : corebb_tree_hidden($user);
    $children = [];
    foreach ($tree['forums'] ?? [] as $row) {
        if ((int)$row['parent_id'] === $id && !isset($hidden[$row['id']])) {
            $children[] = ['id'=>(int)$row['id'],'name'=>$row['name'],'url'=>corebb_board_url((int)$row['id'],1,$row['name'])];
        }
    }
    return $children;
}

/** Add or update a node and its placement as one operation. A moved board carries its descendants. */
function corebb_tree_save(string $table, int $id, int $parent, int $category, array $viewer, callable $save, ?int $privacy = null): array
{
    if (!in_array($table, ['boards','forums'], true) || !corebb_tree_prepare_schema() || !db_begin()) {
        return [false,'Could not prepare the board hierarchy.'];
    }
    try {
        $lock = corebb_db_connection()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $sets = [];
        foreach (['boards','forums'] as $name) {
            $rows = db_all("SELECT * FROM $name ORDER BY id" . $lock);
            if (db_error() !== '') { return [false,'Could not read the board structure.']; }
            $sets[$name] = array_column($rows,null,'id');
        }
        $rows = $sets[$table];
        $current = $rows[$id] ?? null;
        // Older open edit forms do not include the parent selection.
        if ($parent === -1) { $parent = (int)($current['parent_id'] ?? 0); }
        $chain = corebb_tree_chain($rows, $parent);
        if (($id && !$current) || $parent < 0 || $chain === null || in_array($id, $chain, true)) {
            return [false,'Choose an existing parent outside this branch.'];
        }
        $board = $table === 'forums';
        if ($board && $parent) { $category = (int)$rows[$parent]['categoryid']; }
        if ($board && !isset($sets['boards'][$category])) { return [false,'Choose an existing category.']; }
        $moving = !$current || (int)($current['parent_id'] ?? 0) !== $parent || ($board && (int)$current['categoryid'] !== $category);
        $affectsBranch = $moving || ($current && $privacy !== null && $privacy !== (int)($current['private'] ?? 0));
        $subtree = [];
        foreach ($rows as $otherId=>$other) {
            if ($id && in_array($id, corebb_tree_chain($rows, $otherId) ?? [], true)) { $subtree[] = $otherId; }
        }
        if ((int)$viewer['accesslevel'] < 5) {
            $permissions = corebb_tree_permissions($sets);
            $check = array_merge($chain, $affectsBranch ? $subtree : ($id ? [$id] : []));
            foreach ($check as $node) {
                $rules = $board ? $permissions['access'][$node] : $permissions['categories'][$node];
                if ($rules['archive']) { return [false, corebb_secure_archive_denied_message()]; }
            }
            if ($board && $permissions['categories'][$category]['archive']) {
                return [false,corebb_secure_archive_denied_message()];
            }
            if (!$board && $affectsBranch) {
                foreach ($sets['forums'] as $f) {
                    if (in_array((int)$f['categoryid'],$subtree,true) && !empty($f['secure_archive'])) {
                        return [false,corebb_secure_archive_denied_message()];
                    }
                }
            }
        }
        if (!$save($category)) { return [false,'Could not save the board structure.']; }
        $savedId = $id ?: db_insert_id();
        if ($moving) {
            $last = 0;
            foreach ($rows as $row) {
                if ((int)($row['parent_id'] ?? 0) === $parent && (!$board || (int)$row['categoryid'] === $category)) {
                    $last = max($last, (int)$row['position']);
                }
            }
            if (!$savedId || !db_run("UPDATE $table SET parent_id=?,position=? WHERE id=?", [$parent ?: null,$last+1,$savedId])) {
                return [false,'Could not save the parent.'];
            }
            if ($board && $current && (int)$current['categoryid'] !== $category) {
                foreach ($subtree as $node) {
                    if (!db_run('UPDATE forums SET categoryid=? WHERE id=?', [$category,$node])) { return [false,'Could not move the branch.']; }
                }
            }
        }
        if (!db_commit()) { return [false,'Could not save the board structure.']; }
        return [true,''];
    } finally {
        if (corebb_db_connection()->inTransaction()) { db_rollback(); }
        corebb_tree_reset();
    }
}

/** Decode a category or board destination; older forms supplied only the category. */
function corebb_tree_location(array $post, int $category, int $currentParent = 0): array
{
    if (!isset($post['location'])) { return [$currentParent,$category]; }
    if (!is_string($post['location']) || !preg_match('/^([bc])([1-9][0-9]*)$/D',$post['location'],$m)) { return [0,0]; }
    $id = (int)$m[2];
    return $m[1] === 'c' ? [0,$id] : [$id,(int)db_value('SELECT categoryid FROM forums WHERE id=?',[$id],0)];
}

function corebb_tree_has_children(string $table, int $id): bool
{
    foreach (corebb_tree_graph()[$table] ?? [] as $row) {
        if ((int)$row['parent_id'] === $id) { return true; }
    }
    return false;
}
