<?php
declare(strict_types=1);

/* Tickets: create, update, bulk update, replies, team (watchers). */

function log_event(string $tenantId, string $ticketId, ?string $actorId, string $type, string $summary): void
{
    db_insert('TicketEvent', [
        'id' => cuid(), 'tenantId' => $tenantId, 'ticketId' => $ticketId, 'actorId' => $actorId,
        'type' => $type, 'summary' => $summary, 'createdAt' => now_iso(),
    ]);
}

function find_ticket(string $id, string $tenantId): ?array
{
    return q_one('SELECT * FROM "Ticket" WHERE "id" = ? AND "tenantId" = ?', [$id, $tenantId]);
}

function watcher_of(string $ticketId, string $userId): ?array
{
    return q_one('SELECT * FROM "TicketWatcher" WHERE "ticketId" = ? AND "userId" = ?', [$ticketId, $userId]);
}

/** Staff member without a permission (customers are governed by ownership instead). */
function staff_lacks(array $user, string $perm): bool
{
    return is_staff($user['role']) && !can($user, $perm);
}

/** Staff, the requester, or a COLLABORATOR team member may manage a ticket. */
function can_manage_ticket(array $ticket, array $user): bool
{
    if ($ticket['requesterId'] === $user['id']) return true;
    // Staff manage the tickets they can see (all, or assigned / followed ones).
    if (is_staff($user['role'])) return ticket_visible($ticket, $user);
    return (watcher_of($ticket['id'], $user['id'])['role'] ?? null) === 'COLLABORATOR';
}

function ticket_ref(array $t, ?string $priority = null): array
{
    return ['id' => $t['id'], 'number' => (int) $t['number'], 'subject' => $t['subject'], 'priority' => $priority ?? $t['priority']];
}

/** Apply enabled TICKET_CREATED automation rules to a freshly created ticket. */
function apply_automations(string $tenantId, array $ticket, array $statuses, array $priorities, array $sla): void
{
    $rules = q_all('SELECT * FROM "AutomationRule" WHERE "tenantId" = ? AND "enabled" = 1 AND "trigger" = ? ORDER BY "order" ASC, "createdAt" ASC', [$tenantId, 'TICKET_CREATED']);
    if (!$rules) return;
    $cur = ['priority' => $ticket['priority'], 'categoryId' => $ticket['categoryId'], 'status' => $ticket['status'], 'assigneeId' => $ticket['assigneeId']];
    $num = (int) $ticket['number'];

    foreach ($rules as $r) {
        if ($r['conditionField'] === 'priority' && $cur['priority'] !== $r['conditionValue']) continue;
        if ($r['conditionField'] === 'category' && $cur['categoryId'] !== $r['conditionValue']) continue;

        switch ($r['actionType']) {
            case 'ASSIGN':
                $agent = q_one('SELECT "id","name" FROM "User" WHERE "id" = ? AND "tenantId" = ? AND "role" IN (\'SUPER_ADMIN\',\'ADMIN\',\'AGENT\')', [$r['actionValue'], $tenantId]);
                if (!$agent || $cur['assigneeId'] === $agent['id']) break;
                db_update('Ticket', ['assigneeId' => $agent['id'], 'updatedAt' => now_iso()], '"id" = ?', [$ticket['id']]);
                $cur['assigneeId'] = $agent['id'];
                log_event($tenantId, $ticket['id'], null, 'ASSIGNED', "auto-assigned the ticket to {$agent['name']} (rule \"{$r['name']}\")");
                dispatch([
                    'tenantId' => $tenantId, 'recipients' => [$agent['id']], 'category' => 'assigned',
                    'ticket' => ticket_ref($ticket, $cur['priority']),
                    'inAppType' => 'TICKET_ASSIGNED',
                    'inAppMessage' => "You were assigned ticket #$num: {$ticket['subject']}",
                    'pushBody' => 'You were auto-assigned this ticket',
                    'emailLine' => "You were assigned ticket #$num: {$ticket['subject']}.",
                ]);
                break;
            case 'SET_PRIORITY':
                if (!priority_exists($priorities, $r['actionValue']) || $cur['priority'] === $r['actionValue']) break;
                db_update('Ticket', ['priority' => $r['actionValue'], 'dueAt' => compute_due_at($ticket['createdAt'], $r['actionValue'], $sla), 'updatedAt' => now_iso()], '"id" = ?', [$ticket['id']]);
                $cur['priority'] = $r['actionValue'];
                log_event($tenantId, $ticket['id'], null, 'PRIORITY_CHANGED', "set priority to {$r['actionValue']} (rule \"{$r['name']}\")");
                break;
            case 'SET_STATUS':
                $st = null;
                foreach ($statuses as $s) if ($s['key'] === $r['actionValue']) $st = $s;
                if (!$st || $cur['status'] === $r['actionValue']) break;
                db_update('Ticket', ['status' => $r['actionValue'], 'closedAt' => $st['isClosed'] ? now_iso() : null, 'updatedAt' => now_iso()], '"id" = ?', [$ticket['id']]);
                $cur['status'] = $r['actionValue'];
                log_event($tenantId, $ticket['id'], null, 'STATUS_CHANGED', "set status to {$r['actionValue']} (rule \"{$r['name']}\")");
                break;
            case 'ADD_TAG':
                $tag = q_one('SELECT "id","name" FROM "Tag" WHERE "id" = ? AND "tenantId" = ?', [$r['actionValue'], $tenantId]);
                if (!$tag) break;
                if (!q_val('SELECT 1 FROM "TicketTag" WHERE "ticketId" = ? AND "tagId" = ?', [$ticket['id'], $tag['id']])) {
                    db_insert('TicketTag', ['ticketId' => $ticket['id'], 'tagId' => $tag['id']]);
                }
                log_event($tenantId, $ticket['id'], null, 'MEMBER_ADDED', "tagged the ticket #{$tag['name']} (rule \"{$r['name']}\")");
                break;
        }
    }
}

/** Mentioned user ids from sanitized editor HTML. */
function extract_mention_ids(string $html): array
{
    $ids = [];
    if (preg_match_all('/<span[^>]*data-type="mention"[^>]*>/', $html, $m)) {
        foreach ($m[0] as $tag) {
            if (preg_match('/data-id="([^"]+)"/', $tag, $id)) $ids[$id[1]] = true;
        }
    }
    return array_keys($ids);
}

/** Add @mentioned users to the ticket team (as viewers) and notify them. */
function process_mentions(array $ticket, string $tenantId, array $actor, string $html): void
{
    $ids = array_values(array_filter(extract_mention_ids($html), fn ($id) => $id !== $actor['id'] && $id !== $ticket['requesterId']));
    if (!$ids) return;
    $users = q_all('SELECT * FROM "User" WHERE "id" IN (' . in_ph($ids) . ') AND "tenantId" = ?', [...$ids, $tenantId]);
    // Customers can't pull outsiders into a ticket by mentioning them.
    $users = array_values(array_filter($users, fn ($u) => can_add_person($actor, $u) || is_ticket_assignee($ticket, $u['id']) || watcher_of($ticket['id'], $u['id'])));

    $added = [];
    foreach ($users as $u) {
        if (!watcher_of($ticket['id'], $u['id'])) {
            db_insert('TicketWatcher', ['ticketId' => $ticket['id'], 'userId' => $u['id'], 'role' => 'VIEWER', 'createdAt' => now_iso()]);
            log_event($tenantId, $ticket['id'], $actor['id'], 'MEMBER_ADDED', "mentioned {$u['name']}");
        }
        $added[] = $u['id'];
    }
    $num = (int) $ticket['number'];
    dispatch([
        'tenantId' => $tenantId, 'recipients' => $added, 'category' => 'mention', 'ticket' => ticket_ref($ticket), 'actor' => $actor, 'bodyHtml' => $html,
        'inAppType' => 'NEW_COMMENT',
        'inAppMessage' => "{$actor['name']} mentioned you on ticket #$num",
        'pushBody' => "{$actor['name']} mentioned you",
        'emailLine' => "{$actor['name']} mentioned you on ticket #$num.",
    ]);
}

/** Parse the team JSON submitted from the create form. */
function parse_team(mixed $raw): array
{
    if (!is_string($raw) || trim($raw) === '') return [];
    $parsed = json_decode($raw, true);
    if (!is_array($parsed)) return [];
    $seen = [];
    $out = [];
    foreach ($parsed as $item) {
        $userId = (string) ($item['userId'] ?? '');
        $role = is_watcher_role((string) ($item['role'] ?? '')) ? (string) $item['role'] : 'VIEWER';
        if ($userId !== '' && !isset($seen[$userId])) {
            $seen[$userId] = true;
            $out[] = ['userId' => $userId, 'role' => $role];
        }
    }
    return $out;
}

/**
 * Create a ticket for a requester (web form, REST API, support form, app).
 * $data: subject, description (HTML), priority?, categoryId?, groupId?, fields? (key => value), source?
 * $actor: who performs it (defaults to the requester). Returns the ticket row or an error string.
 */
function create_ticket(string $tenantId, array $requester, array $data, ?array $actor = null): array|string
{
    $actor ??= $requester;
    $subject = trim((string) ($data['subject'] ?? ''));
    $categoryId = ($data['categoryId'] ?? '') ?: null;
    if (mb_strlen($subject) < 3) return 'Subject must be at least 3 characters';
    if (mb_strlen($subject) > 140) return 'Subject is too long';
    $description = sanitize_rich_html((string) ($data['description'] ?? ''));
    if (mb_strlen(html_to_text($description)) < 5) return 'Please describe the issue';
    if ($categoryId && !q_val('SELECT 1 FROM "Category" WHERE "id" = ? AND "tenantId" = ?', [$categoryId, $tenantId])) return 'Invalid category';

    $priorities = tenant_priorities($tenantId);
    // The requester's organization may set a default group, agent, priority and CC (Settings → Organizations).
    $orgDef = requester_ticket_defaults($tenantId, $requester['id']);
    if ($orgDef['priority'] && !priority_exists($priorities, $orgDef['priority'])) $orgDef['priority'] = null;
    $priority = (string) ($data['priority'] ?? '') ?: ($orgDef['priority'] ?? '') ?: default_priority_key($priorities);
    if (!priority_exists($priorities, $priority)) return 'Invalid priority';
    $statuses = tenant_statuses($tenantId);
    $sla = tenant_sla($tenantId);

    // Group: explicit, else routed from the category.
    $groupId = ($data['groupId'] ?? '') ?: null;
    if ($groupId && !q_val('SELECT 1 FROM "AgentGroup" WHERE "id" = ? AND "tenantId" = ?', [$groupId, $tenantId])) return 'Invalid group';
    if (!$groupId && $orgDef['groupId'] && q_val('SELECT 1 FROM "AgentGroup" WHERE "id" = ? AND "tenantId" = ?', [$orgDef['groupId'], $tenantId])) $groupId = $orgDef['groupId'];
    if (!$groupId && $categoryId) $groupId = q_val('SELECT "groupId" FROM "Category" WHERE "id" = ?', [$categoryId]) ?: null;

    // Custom fields that apply to this category (customers only fill the visible ones).
    $fieldDefs = fields_for($tenantId, $categoryId, !is_staff($actor['role']));
    $values = validate_fields($fieldDefs, (array) ($data['fields'] ?? []));
    if (is_string($values)) return $values;
    $source = in_array($data['source'] ?? 'web', TICKET_SOURCES, true) ? ($data['source'] ?? 'web') : 'web';
    // Staff may set their own deadline instead of the SLA one.
    $dueOverride = !empty($data['dueAt']) && ts((string) $data['dueAt']) ? iso_from_ts(ts((string) $data['dueAt'])) : null;
    $parentId = ($data['parentId'] ?? '') ?: null;

    $now = now_iso();
    // Per-tenant number = MAX+1. Two simultaneous creates can race for the same
    // number; the UNIQUE(tenantId, number) key rejects one, so retry it.
    for ($attempt = 0; ; $attempt++) {
        try {
            $ticket = db_tx(function () use ($tenantId, $subject, $description, $priority, $categoryId, $groupId, $requester, $statuses, $sla, $now, $source, $dueOverride, $parentId) {
                // Numbers of deleted tickets are never given out again.
                $number = max((int) q_val('SELECT COALESCE(MAX("number"), 0) FROM "Ticket" WHERE "tenantId" = ?', [$tenantId]), (int) tenant_setting($tenantId, 'ticketNumberFloor', 0)) + 1;
                $t = [
                    'id' => cuid(), 'number' => $number, 'subject' => $subject, 'description' => $description,
                    'status' => initial_status_key($statuses), 'priority' => $priority,
                    'createdAt' => $now, 'updatedAt' => $now, 'closedAt' => null,
                    // Support contract of the requester's organization beats the workspace SLA.
                    'dueAt' => $dueOverride ?? contract_due_at($tenantId, $requester['id'], $now) ?? compute_due_at($now, $priority, $sla),
                    'tenantId' => $tenantId, 'requesterId' => $requester['id'], 'assigneeId' => null, 'categoryId' => $categoryId,
                    'groupId' => $groupId, 'source' => $source, 'parentId' => $parentId,
                ];
                db_insert('Ticket', $t);
                return $t;
            });
            break;
        } catch (PDOException $e) {
            $dup = $e->getCode() === '23000' || str_contains($e->getMessage(), 'UNIQUE');
            if (!$dup || $attempt >= 4) throw $e;
            usleep(random_int(5_000, 40_000));
        }
    }
    $number = $ticket['number'];
    if ($values) save_field_values($ticket['id'], $tenantId, $values);

    // Notify all staff in the tenant about the new ticket.
    $staff = pluck(q_all('SELECT "id" FROM "User" WHERE "tenantId" = ? AND "role" IN (\'SUPER_ADMIN\',\'ADMIN\',\'AGENT\') AND "active" = 1 AND "id" <> ?', [$tenantId, $actor['id']]), 'id');
    if ($staff && empty($data['skipNotify'])) {
        dispatch([
            'tenantId' => $tenantId, 'recipients' => $staff, 'category' => 'new_ticket', 'ticket' => ticket_ref($ticket), 'actor' => $actor, 'bodyHtml' => $description,
            'inAppType' => 'NEW_TICKET',
            'inAppMessage' => "New ticket #$number: $subject",
            'pushBody' => "New ticket: $subject",
            'emailLine' => "New ticket #$number from {$requester['name']}: $subject.",
        ]);
    }
    // The customer who opened it gets a confirmation with their ticket number.
    if ($actor['id'] === $requester['id'] && $requester['role'] === 'CUSTOMER' && empty($data['skipNotify'])) {
        dispatch([
            'tenantId' => $tenantId, 'recipients' => [$requester['id']], 'category' => 'received', 'ticket' => ticket_ref($ticket), 'bodyHtml' => $description,
            'inAppType' => 'NEW_TICKET',
            'inAppMessage' => "We received your request #$number",
            'pushBody' => "We received your request #$number",
            'emailLine' => "Thanks — we received your request #$number “{$subject}”. We’ll get back to you as soon as possible.",
        ]);
    }

    log_event($tenantId, $ticket['id'], $actor['id'], 'CREATED', $actor['id'] === $requester['id'] ? 'opened the ticket' . ($source !== 'web' ? " (via $source)" : '') : "opened the ticket for {$requester['name']} (via $source)");
    if ($groupId) {
        $g = q_one('SELECT "name" FROM "AgentGroup" WHERE "id" = ?', [$groupId]);
        log_event($tenantId, $ticket['id'], null, 'GROUP_CHANGED', 'routed the ticket to ' . ($g['name'] ?? 'a group'));
    }
    process_mentions($ticket, $tenantId, $actor, $description);
    apply_automations($tenantId, $ticket, $statuses, $priorities, $sla);
    // The organization's agents take it (if the automations didn't assign it already).
    if ($orgDef['assigneeIds']) org_default_assign($ticket['id'], $tenantId, $orgDef);
    if ($groupId) auto_assign_ticket($ticket['id'], $tenantId);
    // People the organization always copies by email.
    if ($orgDef['cc']) {
        add_ticket_cc($ticket['id'], $orgDef['cc'], null);
        if (empty($data['deferCc']) && empty($data['skipNotify'])) notify_ticket_cc($ticket, $tenantId, "New ticket #$number: $subject", $description);
    }
    reindex_ticket($ticket['id']);
    $fresh = find_ticket($ticket['id'], $tenantId) ?? $ticket;
    ai_triage_after_response($tenantId, $ticket['id']);
    webhook_emit($tenantId, 'ticket.created', ['ticket' => api_ticket_brief($fresh) + ['fields' => $values ?: (object) []]]);
    return $fresh;
}

/**
 * Assign a new ticket to its organization's agents (active staff only): one of them in turn,
 * the least busy, or all together (lead + co-assignees), as set on the organization.
 */
function org_default_assign(string $ticketId, string $tenantId, array $orgDef): void
{
    $t = q_one('SELECT * FROM "Ticket" WHERE "id" = ? AND "tenantId" = ?', [$ticketId, $tenantId]);
    if (!$t || $t['assigneeId']) return;
    [$lead, $co] = pick_org_assignees($tenantId, $orgDef);
    if (!$lead) return;
    $orgName = (string) $orgDef['orgName'];
    db_update('Ticket', ['assigneeId' => $lead['id'], 'updatedAt' => now_iso()], '"id" = ?', [$ticketId]);
    if ($co) set_ticket_co_assignees($ticketId, $lead['id'], pluck($co, 'id'));
    $all = array_merge([$lead], $co);
    $how = count($orgDef['assigneeIds']) > 1 ? ', ' . strtolower(ORG_ASSIGN_MODES[$orgDef['assignMode']][0]) : '';
    log_event($tenantId, $ticketId, null, 'ASSIGNED', 'assigned the ticket to ' . human_list(pluck($all, 'name')) . " (agents of $orgName$how)");
    dispatch([
        'tenantId' => $tenantId, 'recipients' => pluck($all, 'id'), 'category' => 'assigned', 'ticket' => ticket_ref($t),
        'inAppType' => 'TICKET_ASSIGNED',
        'inAppMessage' => "You were assigned ticket #{$t['number']}: {$t['subject']}",
        'pushBody' => 'You were assigned this ticket',
        'emailLine' => "You were assigned ticket #{$t['number']}: {$t['subject']} ($orgName).",
    ]);
}

function act_ticket_create(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    if (str_in($in, 'priority') === '') return ['error' => 'Priority is required'];
    $staff = is_staff($user['role']);
    // Parts of the form the workspace switched off are ignored even if sent.
    $parts = ticket_form_parts($tenantId);
    if (!$parts['forCustomer']) unset($in['requesterMode']);
    if (!$parts['channel']) unset($in['channel']);
    if (!$parts['cc']) unset($in['cc']);
    if (!$parts['team']) unset($in['team']);
    if (!$parts['templates']) unset($in['templateId']);
    if (!$parts['agentOptions']) foreach (['assigneeIds', 'status', 'tagsText', 'internalNote', 'subtasks', 'groupId', 'dueAt'] as $k) unset($in[$k]);

    // Staff can open the ticket for a customer (existing or new) and say how the request came in.
    $requester = $user;
    $source = 'web';
    if ($staff) {
        $mode = str_in($in, 'requesterMode');
        if ($mode === 'customer') {
            $requester = q_one('SELECT * FROM "User" WHERE "id" = ? AND "tenantId" = ? AND "role" = \'CUSTOMER\'', [str_in($in, 'requesterId'), $tenantId]);
            if (!$requester) return ['error' => 'Pick the customer this ticket is for'];
        } elseif ($mode === 'new') {
            $email = strtolower(str_in($in, 'newEmail'));
            $exists = $email !== '' && q_val('SELECT 1 FROM "User" WHERE "email" = ? AND "tenantId" = ?', [$email, $tenantId]);
            if (!$exists && !can($user, 'users.invite')) return ['error' => 'You don’t have permission to add new customers'];
            $requester = find_or_create_customer($tenantId, $email, str_in($in, 'newName'));
            if (is_string($requester)) return ['error' => $requester];
            if ($requester['role'] !== 'CUSTOMER') return ['error' => 'That email belongs to a staff member'];
        }
        $channel = str_in($in, 'channel');
        if (isset(TICKET_CHANNELS[$channel])) $source = $channel;
    }

    // CC addresses (anyone may add them).
    $cc = parse_cc_list(str_in($in, 'cc'));
    if (is_string($cc)) return ['error' => $cc];

    // A template the user may use: its tags, assignees and sub-tasks are applied by staff.
    $tpl = null;
    if (($tid = str_in($in, 'templateId')) !== '') {
        $tpl = q_one('SELECT * FROM "TicketTemplate" WHERE "id" = ? AND "tenantId" = ?', [$tid, $tenantId]);
        if ($tpl && $tpl['audience'] !== 'everyone' && !$staff) $tpl = null;
    }

    $due = $staff && can($user, 'tickets.priority') ? str_in($in, 'dueAt') : '';
    $ticket = create_ticket($tenantId, $requester, [
        'subject' => str_in($in, 'subject'), 'description' => (string) ($in['description'] ?? ''),
        'priority' => str_in($in, 'priority'), 'categoryId' => str_in($in, 'categoryId'),
        'groupId' => $staff && can($user, 'tickets.group') ? str_in($in, 'groupId') : '',
        'fields' => (array) ($in['cf'] ?? []), 'source' => $source, 'dueAt' => $due, 'deferCc' => true,
    ], $user);
    if (is_string($ticket)) return ['error' => $ticket];
    $number = $ticket['number'];
    $subject = $ticket['subject'];

    if ($parts['attachments']) save_uploads(uploaded_files('files'), $tenantId, $user['id'], $ticket['id']);
    if ($cc) add_ticket_cc($ticket['id'], $cc, $user['id']);

    // Opened for a customer: tell them (in the app, by push and email per their settings).
    if ($requester['id'] !== $user['id']) {
        dispatch([
            'tenantId' => $tenantId, 'recipients' => [$requester['id']], 'category' => 'received', 'ticket' => ticket_ref($ticket), 'actor' => $user, 'bodyHtml' => (string) ($in['description'] ?? ''),
            'inAppType' => 'NEW_TICKET',
            'inAppMessage' => "{$user['name']} opened ticket #$number for you: $subject",
            'pushBody' => "{$user['name']} opened this ticket for you",
            'emailLine' => "{$user['name']} opened ticket #$number for you: $subject. You can follow and reply to it here.",
        ]);
    }
    // People copied by email (on the form or by the organization) hear about the new ticket.
    if (ticket_cc($ticket['id'])) notify_ticket_cc($ticket, $tenantId, "New ticket #$number: $subject", sanitize_rich_html((string) ($in['description'] ?? '')));

    if ($staff) {
        $dec = fn ($v) => json_decode((string) $v, true) ?: [];
        // Assignees, status and tags chosen on the form (each still needs its permission).
        $assignees = array_values(array_unique(array_merge(array_map('strval', (array) ($in['assigneeIds'] ?? [])), $tpl ? $dec($tpl['assigneeIds']) : [])));
        $changes = [];
        if ($assignees) { $changes['assigneeIds'] = $assignees; $changes['assigneeIdsSent'] = 1; }
        if (($st = str_in($in, 'status')) !== '') $changes['status'] = $st;
        if ($changes) update_ticket($ticket['id'], $changes, $user, $tenantId);
        if (can($user, 'tickets.tags')) {
            $tagNames = array_merge(preg_split('/[,
]+/', str_in($in, 'tagsText')) ?: [], $tpl ? $dec($tpl['tags']) : []);
            foreach (array_unique(array_filter(array_map('clean_tag', $tagNames))) as $tn) {
                $tagId = q_val('SELECT "id" FROM "Tag" WHERE "tenantId" = ? AND "name" = ?', [$tenantId, $tn]);
                if (!$tagId) { $tagId = cuid(); db_insert('Tag', ['id' => $tagId, 'name' => $tn, 'tenantId' => $tenantId]); }
                if (!q_val('SELECT 1 FROM "TicketTag" WHERE "ticketId" = ? AND "tagId" = ?', [$ticket['id'], $tagId])) db_insert('TicketTag', ['ticketId' => $ticket['id'], 'tagId' => $tagId]);
            }
            reindex_ticket($ticket['id']);
        }
        // A first internal note for the team.
        $noteText = trim((string) ($in['internalNote'] ?? ''));
        $note = $noteText === '' ? '' : sanitize_rich_html('<p>' . nl2br(e($noteText)) . '</p>');
        if (can($user, 'tickets.internal') && mb_strlen(trim(html_to_text($note))) > 0) {
            add_comment(find_ticket($ticket['id'], $tenantId), $user, $tenantId, $note, true);
        }
        // Sub-tickets: one per line (plus the template's).
        $lines = preg_split('/\r?\n/', (string) ($in['subtasks'] ?? '')) ?: [];
        $lines = array_merge($tpl ? $dec($tpl['subtasks']) : [], $lines);
        $parent = find_ticket($ticket['id'], $tenantId);
        foreach (array_slice(array_values(array_unique(array_filter(array_map(fn ($l) => trim((string) $l), $lines), fn ($l) => mb_strlen($l) >= 3))), 0, 20) as $line) {
            create_subticket($parent, $user, $tenantId, mb_substr($line, 0, 140));
        }
    }

    // Team members chosen on the create form.
    $team = parse_team($in['team'] ?? '');
    if ($team) {
        $ids = pluck($team, 'userId');
        $valid = array_flip(pluck(array_filter(q_all('SELECT * FROM "User" WHERE "id" IN (' . in_ph($ids) . ') AND "tenantId" = ?', [...$ids, $tenantId]), fn ($u) => can_add_person($user, $u)), 'id'));
        $rows = array_values(array_filter($team, fn ($t) => isset($valid[$t['userId']]) && $t['userId'] !== $user['id'] && $t['userId'] !== $requester['id']));
        foreach ($rows as $r) {
            db_insert('TicketWatcher', ['ticketId' => $ticket['id'], 'userId' => $r['userId'], 'role' => $r['role'], 'createdAt' => now_iso()]);
        }
        if ($rows) {
            dispatch([
                'tenantId' => $tenantId, 'recipients' => pluck($rows, 'userId'), 'category' => 'team', 'ticket' => ticket_ref($ticket), 'actor' => $user,
                'inAppType' => 'NEW_TICKET',
                'inAppMessage' => "You were added to ticket #$number: $subject",
                'pushBody' => "{$user['name']} added you to this ticket",
                'emailLine' => "{$user['name']} added you to ticket #$number: $subject.",
            ]);
        }
    }
    redirect('/tickets/' . $ticket['id']);
}

/**
 * Update ticket fields. $in may contain status, priority, assigneeId, categoryId
 * ("" for assigneeId/categoryId means clear). Returns false when nothing applied.
 */
function update_ticket(string $ticketId, array $in, array $user, string $tenantId): bool
{
    $ticket = find_ticket($ticketId, $tenantId);
    if (!$ticket || !can_manage_ticket($ticket, $user)) return false;

    $status = isset($in['status']) && $in['status'] !== '' ? (string) $in['status'] : null;
    $priority = isset($in['priority']) && $in['priority'] !== '' ? (string) $in['priority'] : null;
    $assigneeSet = array_key_exists('assigneeId', $in);
    $assigneeId = $assigneeSet ? ((string) $in['assigneeId'] ?: null) : null;
    // Everyone on the ticket before the change: lead first, then co-assignees.
    $curList = ticket_assignee_ids($ticket);
    $wantList = null;
    if (array_key_exists('assigneeIds', $in) || !empty($in['assigneeIdsSent'])) {
        $wantList = array_values(array_unique(array_filter(array_map('strval', (array) ($in['assigneeIds'] ?? [])))));
        // Keep the current lead first while they stay on the ticket.
        if ($curList && in_array($curList[0], $wantList, true)) $wantList = array_values(array_unique([$curList[0], ...$wantList]));
    } elseif ($assigneeSet) {
        // A single assignee (list, bulk, macro, API) changes the lead; co-assignees stay unless the ticket is unassigned.
        $wantList = $assigneeId ? array_values(array_unique([$assigneeId, ...array_slice($curList, 1)])) : [];
    }
    if ($wantList !== null) {
        $wantList = array_slice($wantList, 0, 10);
        $assigneeSet = true;
        $assigneeId = $wantList[0] ?? null;
    }
    $categorySet = array_key_exists('categoryId', $in);
    $categoryId = $categorySet ? ((string) $in['categoryId'] ?: null) : null;
    $groupSet = array_key_exists('groupId', $in);
    $groupId = $groupSet ? ((string) $in['groupId'] ?: null) : null;
    // Only staff route tickets between groups.
    if (!is_staff($user['role'])) { $groupSet = false; $groupId = null; }
    // Only staff decide who works on a ticket.
    if (!is_staff($user['role'])) { $wantList = null; $assigneeSet = false; $assigneeId = null; }

    // Staff field-level permissions (customers keep their requester/collaborator rights).
    if (is_staff($user['role'])) {
        if (!can($user, 'tickets.status')) $status = null;
        if (!can($user, 'tickets.priority')) $priority = null;
        if ($categorySet && !can($user, 'tickets.category')) { $categorySet = false; $categoryId = null; }
        // Adding or removing yourself is always allowed; changing anyone else needs the permission.
        if ($wantList !== null && !can($user, 'tickets.assign')) {
            $touched = array_values(array_diff(array_merge(array_diff($wantList, $curList), array_diff($curList, $wantList)), [$user['id']]));
            $leadSwap = ($curList[0] ?? null) !== ($wantList[0] ?? null) && !in_array($wantList[0] ?? null, [$user['id'], null], true) && !in_array($wantList[0] ?? null, $curList, true);
            if ($touched || $leadSwap) { $assigneeSet = false; $assigneeId = null; $wantList = null; }
        }
        if ($groupSet && !can($user, 'tickets.group')) { $groupSet = false; $groupId = null; }
        if (!$status && !$priority && !$assigneeSet && !$categorySet && !$groupSet) return false;
    }

    $assigneeName = null;
    $assigneeNames = [];
    if ($wantList) {
        $found = array_column(q_all('SELECT "id","name" FROM "User" WHERE "tenantId" = ? AND "role" IN (\'SUPER_ADMIN\',\'ADMIN\',\'AGENT\') AND "id" IN (' . in_ph($wantList) . ')', [$tenantId, ...$wantList]), 'name', 'id');
        if (count($found) !== count($wantList)) return false;
        $assigneeNames = array_map(fn ($id) => $found[$id], $wantList);
        $assigneeName = $assigneeNames[0];
    }
    $groupName = null;
    if ($groupId) {
        $g = q_one('SELECT "name" FROM "AgentGroup" WHERE "id" = ? AND "tenantId" = ?', [$groupId, $tenantId]);
        if (!$g) return false;
        $groupName = $g['name'];
    }
    $categoryName = null;
    if ($categoryId) {
        $c = q_one('SELECT "name" FROM "Category" WHERE "id" = ? AND "tenantId" = ?', [$categoryId, $tenantId]);
        if (!$c) return false;
        $categoryName = $c['name'];
    }

    $targetClosed = false;
    $statusFrom = $ticket['status'];
    $statusTo = $status ?? '';
    if ($status) {
        $statuses = tenant_statuses($tenantId);
        $st = null;
        foreach ($statuses as $s) if ($s['key'] === $status) $st = $s;
        if (!$st) return false;
        $targetClosed = $st['isClosed'];
        $statusFrom = resolve_status($statuses, $ticket['status'])['label'];
        $statusTo = $st['label'];
    }

    $prioFrom = $ticket['priority'];
    $prioTo = $priority ?? '';
    if ($priority) {
        $priorities = tenant_priorities($tenantId);
        if (!priority_exists($priorities, $priority)) return false;
        $prioFrom = resolve_priority($priorities, $ticket['priority'])['label'];
        $prioTo = resolve_priority($priorities, $priority)['label'];
    }

    $statusChanged = $status && $status !== $ticket['status'];
    $priorityChanged = $priority && $priority !== $ticket['priority'];
    $assigneeChanged = $wantList !== null && $wantList !== $curList;
    $categoryChanged = $categorySet && $categoryId !== $ticket['categoryId'];
    $groupChanged = $groupSet && $groupId !== ($ticket['groupId'] ?? null);

    $data = ['updatedAt' => now_iso()];
    if ($status) {
        $data['status'] = $status;
        // Moving into a closed status stamps closedAt; staying closed keeps the original stamp.
        $data['closedAt'] = $targetClosed ? ($statusChanged || !$ticket['closedAt'] ? now_iso() : $ticket['closedAt']) : null;
    }
    if ($priority) {
        $data['priority'] = $priority;
        if ($priorityChanged) $data['dueAt'] = compute_due_at($ticket['createdAt'], $priority, tenant_sla($tenantId));
    }
    if ($assigneeChanged) $data['assigneeId'] = $assigneeId;
    if ($categorySet) $data['categoryId'] = $categoryId;
    if ($groupSet) $data['groupId'] = $groupId;
    db_update('Ticket', $data, '"id" = ?', [$ticketId]);
    if ($assigneeChanged) set_ticket_co_assignees($ticketId, $assigneeId, array_slice($wantList, 1));
    if ($groupChanged) log_event($tenantId, $ticketId, $user['id'], 'GROUP_CHANGED', $groupName ? "moved the ticket to the $groupName group" : 'removed the group');

    if ($statusChanged) log_event($tenantId, $ticketId, $user['id'], 'STATUS_CHANGED', "changed status from $statusFrom to $statusTo");
    if ($priorityChanged) log_event($tenantId, $ticketId, $user['id'], 'PRIORITY_CHANGED', "changed priority from $prioFrom to $prioTo");
    if ($assigneeChanged) log_event($tenantId, $ticketId, $user['id'], 'ASSIGNED', $assigneeNames ? 'assigned the ticket to ' . human_list($assigneeNames) : 'unassigned the ticket');
    if ($assigneeChanged || $categoryChanged) reindex_ticket($ticketId);
    if ($categoryChanged) log_event($tenantId, $ticketId, $user['id'], 'CATEGORY_CHANGED', $categoryName ? "set the category to $categoryName" : 'removed the category');

    $eff = ticket_ref($ticket, $priority ?? $ticket['priority']);
    $num = (int) $ticket['number'];
    if ($statusChanged) {
        $recipients = [$ticket['requesterId'], ...pluck(q_all('SELECT "userId" FROM "TicketWatcher" WHERE "ticketId" = ?', [$ticketId]), 'userId')];
        $recipients = array_values(array_filter(array_unique($recipients), fn ($id) => $id !== $user['id']));
        dispatch([
            'tenantId' => $tenantId, 'recipients' => $recipients, 'category' => 'status', 'ticket' => $eff, 'actor' => $user, 'status' => $statusTo,
            'inAppType' => 'STATUS_CHANGED',
            'inAppMessage' => "Ticket #$num is now $statusTo",
            'pushBody' => "Status is now $statusTo",
            'emailLine' => "Ticket #$num is now $statusTo.",
        ]);
    }
    if ($statusChanged) notify_ticket_cc($ticket, $tenantId, "Ticket #$num is now $statusTo");
    $newlyAssigned = $assigneeChanged ? array_values(array_diff($wantList, $curList, [$user['id']])) : [];
    if ($newlyAssigned) {
        dispatch([
            'tenantId' => $tenantId, 'recipients' => $newlyAssigned, 'category' => 'assigned', 'ticket' => $eff, 'actor' => $user,
            'inAppType' => 'TICKET_ASSIGNED',
            'inAppMessage' => "You were assigned ticket #$num: {$ticket['subject']}",
            'pushBody' => 'You were assigned this ticket',
            'emailLine' => "You were assigned ticket #$num: {$ticket['subject']}.",
        ]);
    }
    // A ticket moved into a group with automatic assignment (and nobody on it yet).
    if ($groupChanged && $groupId && !($data['assigneeId'] ?? $ticket['assigneeId'])) auto_assign_ticket($ticketId, $tenantId);

    if ($statusChanged || $priorityChanged || $assigneeChanged || $categoryChanged || $groupChanged) {
        $fresh = find_ticket($ticketId, $tenantId);
        $changes = [];
        if ($statusChanged) $changes['status'] = ['from' => $ticket['status'], 'to' => $status];
        if ($priorityChanged) $changes['priority'] = ['from' => $ticket['priority'], 'to' => $priority];
        if ($assigneeChanged) {
            $changes['assignee'] = ['from' => $ticket['assigneeId'], 'to' => $fresh['assigneeId']];
            $changes['assignees'] = ['from' => $curList, 'to' => $wantList];
        }
        if ($categoryChanged) $changes['category'] = ['from' => $ticket['categoryId'], 'to' => $categoryId];
        if ($groupChanged) $changes['group'] = ['from' => $ticket['groupId'] ?? null, 'to' => $groupId];
        webhook_emit($tenantId, 'ticket.updated', ['ticket' => api_ticket_brief($fresh), 'changes' => $changes, 'actor' => ['id' => $user['id'], 'name' => $user['name']]]);
        if ($statusChanged && $targetClosed) {
            webhook_emit($tenantId, 'ticket.closed', ['ticket' => api_ticket_brief($fresh)]);
            if ($user['id'] !== $fresh['requesterId']) csat_on_closed($fresh, $tenantId);
        }
    }
    return true;
}

function act_ticket_update(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    // The due date is sent with every autosave of the Properties form; act only when it was edited.
    if (array_key_exists('dueAt', $in) && str_in($in, 'dueAt') !== str_in($in, 'dueAtWas')) {
        if ($err = ticket_set_due(str_in($in, 'ticketId'), str_in($in, 'dueAt'), $user, $tenantId)) return ['error' => $err];
    }
    $fields = array_intersect_key($in, array_flip(['status', 'priority', 'assigneeId', 'assigneeIds', 'assigneeIdsSent', 'categoryId', 'groupId']));
    if (update_ticket(str_in($in, 'ticketId'), $fields, $user, $tenantId) === false && $fields) {
        return ['error' => 'You don’t have permission to make that change'];
    }
    return ['ok' => true];
}

/**
 * Set a ticket's due date (staff who can change the priority). An empty value
 * goes back to the deadline of the support contract or the SLA. Returns an error or null.
 */
function ticket_set_due(string $ticketId, string $value, array $user, string $tenantId): ?string
{
    $t = find_ticket($ticketId, $tenantId);
    if (!$t || !is_staff($user['role']) || !can_manage_ticket($t, $user) || !can($user, 'tickets.priority')) return 'You don’t have permission to change the due date';
    if ($value === '') {
        $due = contract_due_at($tenantId, $t['requesterId'], $t['createdAt']) ?? compute_due_at($t['createdAt'], $t['priority'], tenant_sla($tenantId));
    } else {
        $ts = ts($value);
        if (!$ts) return 'That date isn’t valid';
        $due = iso_from_ts($ts);
    }
    if ($due === $t['dueAt'] || ($due && $t['dueAt'] && abs(ts($due) - ts($t['dueAt'])) < 60)) return null;
    db_update('Ticket', ['dueAt' => $due, 'updatedAt' => now_iso()], '"id" = ?', [$t['id']]);
    log_event($tenantId, $t['id'], $user['id'], 'DUE_CHANGED', $value === ''
        ? ($due ? 'reset the due date to ' . date('j M Y H:i', (int) ts($due)) . ' (SLA)' : 'removed the due date')
        : 'set the due date to ' . date('j M Y H:i', (int) ts($due)));
    return null;
}

/** Apply the same change to many tickets at once (staff only). */
function act_ticket_bulk(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    if (!is_staff($user['role']) || !can($user, 'tickets.bulk')) return ['error' => 'You don’t have permission to bulk edit'];
    $ids = json_decode((string) ($in['ids'] ?? '[]'), true);
    if (!is_array($ids)) return ['error' => 'Invalid selection'];

    $changes = [];
    if (($in['status'] ?? '') !== '') $changes['status'] = (string) $in['status'];
    if (($in['priority'] ?? '') !== '') $changes['priority'] = (string) $in['priority'];
    if (array_key_exists('assigneeId', $in) && $in['assigneeId'] !== '__nochange__') $changes['assigneeId'] = (string) $in['assigneeId'];
    if (!$changes) return ['ok' => true];

    foreach (array_slice($ids, 0, 100) as $id) {
        update_ticket((string) $id, $changes, $user, $tenantId);
    }
    return ['ok' => true];
}

function act_comment_add(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    $ticketId = str_in($in, 'ticketId');
    $ticket = find_ticket($ticketId, $tenantId);
    if (!$ticket) return ['error' => 'Ticket not found'];

    // Only people who can see the ticket may reply.
    if (!ticket_visible($ticket, $user)) return ['error' => 'Not allowed'];

    $body = sanitize_rich_html((string) ($in['body'] ?? ''));
    $files = uploaded_files('files');
    $hasFiles = (bool) array_filter($files, 'file_ok');
    if (mb_strlen(html_to_text($body)) < 1 && !str_contains($body, '<img') && !$hasFiles) {
        return ['error' => 'Comment cannot be empty'];
    }

    $wantsInternal = ($in['isInternal'] ?? '') === 'on';
    // Never turn a requested internal note into a public reply.
    if ($wantsInternal && (!is_staff($user['role']) || !can($user, 'tickets.internal'))) {
        return ['error' => 'You don’t have permission to write internal notes'];
    }
    $isInternal = $wantsInternal;
    if (!$isInternal && staff_lacks($user, 'tickets.reply') && $user['id'] !== $ticket['requesterId']) {
        return ['error' => 'You can only add internal notes on tickets'];
    }
    // Attachment rules (Settings → General → Attachments) — say what's wrong instead of dropping files silently.
    $staff = is_staff($user['role']);
    if ($hasFiles) {
        if (!$staff && !attachment_settings($tenantId)['customerUploads']) return ['error' => 'Attaching files is turned off for customers'];
        if ($problems = upload_problems($files, $tenantId)) return ['error' => implode(' · ', $problems)];
    }
    // The agent's signature goes under public replies (unless unticked).
    if ($staff && !$isInternal && ($in['addSignature'] ?? 'on') === 'on' && html_to_text($body) !== '') {
        $body = with_signature($body, sanitize_rich_html(user_signature($user)));
    }
    $staffOnlyFiles = $staff && ($in['filesStaffOnly'] ?? '') === 'on' && attachment_settings($tenantId)['staffOnly'];
    $commentId = add_comment($ticket, $user, $tenantId, $body, $isInternal, $hasFiles ? $files : [], $staffOnlyFiles);
    // "Time spent" next to the reply box.
    if ($staff && can($user, 'time.log') && ($min = parse_minutes(str_in($in, 'timeSpent'))) && $min > 0) {
        add_time_entry($tenantId, $ticket['id'], $user['id'], $min, true, $isInternal ? 'Internal note' : 'Reply');
    }
    return ['ok' => true, 'back' => '/tickets/' . $ticket['id'] . '#c-' . $commentId];
}

/**
 * Store a reply/internal note and run every side effect (attachments, mentions,
 * reopen-on-customer-reply, first-response time, search index, notifications).
 * $body must already be sanitized. Shared by replies and macros.
 */
function add_comment(array $ticket, array $user, string $tenantId, string $body, bool $isInternal, array $files = [], bool $staffOnlyFiles = false): string
{
    $ticketId = $ticket['id'];
    $now = now_iso();
    $commentId = cuid();
    db_insert('Comment', [
        'id' => $commentId, 'body' => $body, 'isInternal' => $isInternal ? 1 : 0, 'createdAt' => $now,
        'tenantId' => $tenantId, 'ticketId' => $ticketId, 'authorId' => $user['id'],
    ]);
    if ($files) save_uploads($files, $tenantId, $user['id'], $ticketId, $commentId, $staffOnlyFiles);

    // First public staff reply = first response (SLA / reports).
    if (!$isInternal && is_staff($user['role']) && $user['id'] !== $ticket['requesterId'] && empty($ticket['firstResponseAt'])) {
        db_update('Ticket', ['firstResponseAt' => $now], '"id" = ? AND "firstResponseAt" IS NULL', [$ticketId]);
    }

    if (!$isInternal) process_mentions($ticket, $tenantId, $user, $body);

    // Reopen a resolved/closed ticket when the requester replies.
    if (!is_staff($user['role'])) {
        $statuses = tenant_statuses($tenantId);
        if (resolve_status($statuses, $ticket['status'])['isClosed']) {
            db_update('Ticket', ['status' => open_status_key($statuses), 'closedAt' => null, 'updatedAt' => now_iso()], '"id" = ?', [$ticketId]);
            log_event($tenantId, $ticketId, $user['id'], 'REOPENED', 'reopened the ticket by replying');
        }
    } elseif (!$isInternal && $ticket['status'] === 'NEW' && $user['id'] !== $ticket['requesterId']) {
        // An agent answered a new ticket: it is being worked on now.
        $statuses = tenant_statuses($tenantId);
        if (($open = open_status_key($statuses)) !== 'NEW') {
            db_update('Ticket', ['status' => $open, 'updatedAt' => now_iso()], '"id" = ? AND "status" = ?', [$ticketId, 'NEW']);
            log_event($tenantId, $ticketId, $user['id'], 'STATUS_CHANGED', 'changed status from NEW to ' . $open . ' by replying');
        }
    }
    db_update('Ticket', ['updatedAt' => now_iso()], '"id" = ?', [$ticketId]);
    if (!$isInternal) reindex_ticket($ticketId);
    // People copied by email get public replies.
    if (!$isInternal) notify_ticket_cc($ticket, $tenantId, $user['name'] . ' replied on ticket #' . (int) $ticket['number'], $body);

    // Notify requester, assignee and watchers (internal notes → staff only).
    $watchers = q_all('SELECT u."id", u."role" FROM "TicketWatcher" w JOIN "User" u ON u."id" = w."userId" WHERE w."ticketId" = ?', [$ticketId]);
    $recipients = [];
    if (!$isInternal && $ticket['requesterId'] !== $user['id']) $recipients[] = $ticket['requesterId'];
    foreach (ticket_assignee_ids($ticket) as $aid) if ($aid !== $user['id']) $recipients[] = $aid;
    foreach ($watchers as $w) {
        if ($w['id'] === $user['id']) continue;
        if ($isInternal && !is_staff($w['role'])) continue;
        $recipients[] = $w['id'];
    }
    $num = (int) $ticket['number'];
    dispatch([
        'tenantId' => $tenantId, 'recipients' => $recipients, 'category' => 'reply', 'ticket' => ticket_ref($ticket), 'actor' => $user, 'bodyHtml' => $body,
        'inAppType' => 'NEW_COMMENT',
        'inAppMessage' => ($isInternal ? 'Internal note' : 'New reply') . " on ticket #$num",
        'pushBody' => $user['name'] . ($isInternal ? ' added an internal note' : ' replied'),
        'emailLine' => $user['name'] . ($isInternal ? ' added an internal note' : ' replied') . " on ticket #$num.",
    ]);
    // Viber / WhatsApp tickets: public staff replies go back to the customer on that app.
    channel_reply_hook($ticket, $user, $tenantId, $body, $isInternal);
    webhook_emit($tenantId, 'comment.created', ['ticket' => api_ticket_brief(find_ticket($ticketId, $tenantId) ?? $ticket), 'comment' => ['id' => $commentId, 'internal' => $isInternal, 'body' => $body, 'text' => html_to_text($body), 'author' => ['id' => $user['id'], 'name' => $user['name'], 'role' => $user['role']], 'createdAt' => $now]]);
    return $commentId;
}

function act_watcher_add(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    $ticket = find_ticket(str_in($in, 'ticketId'), $tenantId);
    if (!$ticket || !can_manage_ticket($ticket, $user)) return ['error' => 'Not allowed'];
    if (staff_lacks($user, 'tickets.team')) return ['error' => 'You don’t have permission to manage followers'];

    $userId = str_in($in, 'userId');
    $role = is_watcher_role(str_in($in, 'role')) ? str_in($in, 'role') : 'VIEWER';
    if (!$userId || $userId === $ticket['requesterId']) return null;
    $target = q_one('SELECT * FROM "User" WHERE "id" = ? AND "tenantId" = ?', [$userId, $tenantId]);
    if (!$target) return null;
    if (!can_add_person($user, $target) && !watcher_of($ticket['id'], $userId)) return ['error' => 'You can only add people from your own organization'];

    if (watcher_of($ticket['id'], $userId)) {
        db_update('TicketWatcher', ['role' => $role], '"ticketId" = ? AND "userId" = ?', [$ticket['id'], $userId]);
    } else {
        db_insert('TicketWatcher', ['ticketId' => $ticket['id'], 'userId' => $userId, 'role' => $role, 'createdAt' => now_iso()]);
    }
    log_event($tenantId, $ticket['id'], $user['id'], 'MEMBER_ADDED', "added {$target['name']} to the team as " . WATCHER_ROLE_LABELS[$role]);

    if ($userId !== $user['id']) {
        $num = (int) $ticket['number'];
        dispatch([
            'tenantId' => $tenantId, 'recipients' => [$userId], 'category' => 'team', 'ticket' => ticket_ref($ticket), 'actor' => $user,
            'inAppType' => 'NEW_TICKET',
            'inAppMessage' => "You were added to ticket #$num",
            'pushBody' => "{$user['name']} added you to this ticket",
            'emailLine' => "{$user['name']} added you to ticket #$num.",
        ]);
    }
    return ['ok' => true];
}

function act_watcher_role(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    $ticket = find_ticket(str_in($in, 'ticketId'), $tenantId);
    if (!$ticket || !can_manage_ticket($ticket, $user)) return ['error' => 'Not allowed'];
    if (staff_lacks($user, 'tickets.team')) return ['error' => 'You don’t have permission to manage followers'];
    $userId = str_in($in, 'userId');
    $role = str_in($in, 'role');
    if (!$userId || !is_watcher_role($role)) return null;

    db_update('TicketWatcher', ['role' => $role], '"ticketId" = ? AND "userId" = ?', [$ticket['id'], $userId]);
    $target = q_one('SELECT "name" FROM "User" WHERE "id" = ?', [$userId]);
    if ($target) log_event($tenantId, $ticket['id'], $user['id'], 'MEMBER_ROLE_CHANGED', "changed {$target['name']}'s role to " . WATCHER_ROLE_LABELS[$role]);
    return ['ok' => true];
}

function act_watcher_remove(array $in): ?array
{
    [$user, $tenantId] = require_tenant_user();
    $ticket = find_ticket(str_in($in, 'ticketId'), $tenantId);
    if (!$ticket || !can_manage_ticket($ticket, $user)) return ['error' => 'Not allowed'];
    if (staff_lacks($user, 'tickets.team')) return ['error' => 'You don’t have permission to manage followers'];
    $userId = str_in($in, 'userId');
    if (!$userId) return null;

    $target = q_one('SELECT "name" FROM "User" WHERE "id" = ?', [$userId]);
    $removed = q('DELETE FROM "TicketWatcher" WHERE "ticketId" = ? AND "userId" = ?', [$ticket['id'], $userId])->rowCount();
    if ($removed > 0 && $target) log_event($tenantId, $ticket['id'], $user['id'], 'MEMBER_REMOVED', "removed {$target['name']} from the team");
    return ['ok' => true];
}
