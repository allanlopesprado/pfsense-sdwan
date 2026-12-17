<?php
require_once('guiconfig.inc');
define('SDWAN_GUI', true);
require_once(__DIR__ . '/ui.inc.php');
require_once('/usr/local/pkg/sdwan_steering.inc');

$pgtitle = [gettext('Services'), gettext('SD-WAN'), gettext('Forwarding')];
if (!sdwan_can_view_forwarding()) {
	http_response_code(403);
	include('head.inc');
	sdwan_ui_tabs('forwarding');
	print_info_box(gettext('Access to Firewall > Rules and System > Routing > Gateway Groups is required to inspect forwarding.'), 'warning', false);
	include('foot.inc');
	return;
}

$native_edit = sdwan_can_edit_forwarding();
$can_expand = $native_edit && isAllowedPage('/sdwan/policies.php');
$can_reconnect = $native_edit && isAllowedPage('/diag_dump_states.php');
$supported = sdwan_steering_supported();
$is_post = $_SERVER['REQUEST_METHOD'] === 'POST';
$form_source = $is_post ? $_POST : $_GET;
$policy_name = sdwan_ui_choice_value(sdwan_ui_scalar($form_source, 'policy'));
$group_name = sdwan_ui_choice_value(sdwan_ui_scalar($form_source, 'group'));
$errors = [];
$notice = '';

if ($is_post) {
	$action = sdwan_ui_scalar($_POST, 'action');
	$revision = sdwan_ui_scalar($_POST, 'revision');
	if (!$native_edit) {
		http_response_code(403);
		$errors[] = gettext('Editing firewall rules and gateway groups requires additional privileges.');
	} elseif (in_array($action, ['bind', 'expand'], true) && !$supported) {
		$errors[] = gettext('This firewall supports forwarding previews only.');
	} elseif ($action === 'expand') {
		if (!$can_expand) {
			http_response_code(403);
			$errors[] = gettext('Adding gateways requires access to edit SD-WAN policies.');
		} elseif (($_POST['confirm_expand'] ?? null) !== '1') {
			$errors[] = gettext('Confirm the additional gateways before updating the binding.');
		} else {
			$errors = sdwan_steering_expand($policy_name, $group_name, $revision, $can_reconnect);
		}
	} elseif ($action === 'bind') {
		$errors = sdwan_steering_bind($policy_name, $group_name, $revision);
	} elseif ($action === 'reconnect' && $supported && $can_reconnect) {
		$operation = sdwan_steering_reconnect($group_name,
		    sdwan_ui_choice_value(sdwan_ui_scalar($_POST, 'gateway')), $revision);
		$errors = $operation['errors'];
		if (!$errors) {
			$notice = sprintf(gettext('Sessions marked for reconnection: %d.'), $operation['count']);
		}
	} elseif ($action === 'unbind') {
		$errors = sdwan_steering_unbind($group_name, $revision);
	} else {
		$errors[] = gettext('Unknown forwarding action.');
	}
	if (!$errors && $notice === '') {
		header('Location: /sdwan/forwarding.php?' . http_build_query(['policy' => $policy_name, 'group' => $group_name]), true, 303);
		exit;
	}
}

/* A denied edit can reload config.xml. Build the page from one current view. */
try {
	$sdwan = sdwan_get_config();
	$bindings_by_group = sdwan_steering_bindings();
} catch (UnexpectedValueException $error) {
	include('head.inc');
	sdwan_ui_tabs('forwarding');
	print_input_errors(array_unique([...$errors, $error->getMessage()]));
	include('foot.inc');
	return;
}
$policy_names = array_column($sdwan['policies'], 'name');
$groups = config_get_path('gateways/gateway_group', []);
$groups_by_name = array_column(is_array($groups) ? $groups : [], null, 'name');
if (!$is_post && $group_name === '' && $policy_name === '' && count($bindings_by_group) === 1) {
	$only = reset($bindings_by_group);
	$group_name = $only['group'];
	$policy_name = $only['policy'];
}
$binding = $bindings_by_group[$group_name] ?? null;
$preview = null;
if ($policy_name !== '' || $group_name !== '') {
	$review_expansion = $supported && $can_expand && ($binding['policy'] ?? null) === $policy_name;
	$preview = sdwan_steering_preview($sdwan, $policy_name, $group_name, $review_expansion, $can_reconnect);
}
$group = $groups_by_name[$group_name] ?? null;
$native_rules = [];
if ($group !== null) {
	$rules = config_get_path('filter/rule', []);
	foreach (is_array($rules) ? $rules : [] as $rule) {
		if (($rule['gateway'] ?? '') === $group_name) {
			$native_rules[] = $rule;
		}
	}
}
$sample = sdwan_ui_snapshot($sdwan, null, $sample_state);
$winner = $sample['policies'][$policy_name]['selected'] ?? null;
$member_gateways = array_column($sdwan['members'], 'gateway', 'name');
$member_names = array_column($sdwan['members'], 'name', 'gateway');
$policy_members = array_column($sdwan['policies'], 'members', 'name')[$policy_name] ?? [];
$strategy = array_column($sdwan['policies'], 'strategy', 'name')[$policy_name] ?? '';
$gateways = array_keys($sample['policies'][$policy_name]['candidates'] ?? [], 'Eligible', true);
$gateway_name = $strategy === 'balance' && $gateways
    ? implode(', ', array_map(static fn($name) => $member_gateways[$name] ?? $name, $gateways))
    : ($member_gateways[$winner ?? ''] ?? null);
$steering = $sample['steering'][$group_name] ?? [];
$binding_current = false;
if ($binding !== null && $supported) {
	$binding_preview = $binding['policy'] === $policy_name ? $preview :
	    sdwan_steering_preview($sdwan, $binding['policy'], $group_name);
	$binding_current = sdwan_steering_preflight_matches($binding, $binding_preview) &&
	    $binding['policy_revision'] === $binding_preview['binding']['policy_revision'];
}
$target = $binding_current && ($steering['revision'] ?? null) === sdwan_config_revision($binding) &&
    in_array($steering['gateway'] ?? null, $binding['gateways'], true)
    ? implode(', ', $steering['pool'] ?? [$steering['gateway']]) : null;
$pf_labels = [
	'applied' => gettext('Matching route rule loaded in PF'),
	'blocked' => gettext('Matching block rule loaded in PF'),
	'binding_changed' => gettext('Native rules or policy no longer match the approved binding'),
	'observing' => gettext('Waiting for an observation of this binding. New connections can be blocked until PF confirms a path.'),
	'pending' => gettext('Active filter differs from the current decision'),
	'requested' => gettext('Reload requested. Waiting for PF confirmation'),
	'divergent' => gettext('Persistent divergence. Automatic retries exhausted'),
	'observation_unavailable' => sdwan_ui_sample_notice($sample_state),
	'unavailable' => gettext('Filter verification unavailable'),
];
$inventory = sdwan_gateways();
$receipt = sdwan_steering_read_receipt(SDWAN_SNAPSHOT_PATH . '.forwarded');
$rules = $supported && (($binding_current && $sample !== null) || isset($receipt['withdrawal']))
    ? sdwan_steering_pf_rules() : null;
$filter_status = match (true) {
	$binding === null => null,
	!$supported => 'unavailable',
	!$binding_current => 'binding_changed',
	$sample === null => 'observation_unavailable',
	($steering['revision'] ?? null) !== sdwan_config_revision($binding) => 'observing',
	default => sdwan_steering_pf_status($binding, $steering, $inventory, $rules, $binding_preview['rule_pairs']),
};
if ($filter_status === 'pending' && isset($sample['steering'])) {
	if (($receipt['signature'] ?? null) === sdwan_steering_runtime_signature($sample, $inventory) &&
	    !$receipt['confirmed']) {
		$age = time() - $receipt['requested_at'];
		if ($age >= SDWAN_RELOAD_RETRY_INTERVAL && $receipt['attempts'] >= SDWAN_RELOAD_MAX_ATTEMPTS) {
			$filter_status = 'divergent';
		} elseif ($receipt['accepted'] && $age >= 0 && $age < SDWAN_RELOAD_RETRY_INTERVAL) {
			$filter_status = 'requested';
		}
	}
}
$default_families = [];
foreach (['defaultgw4' => 'IPv4', 'defaultgw6' => 'IPv6'] as $key => $family) {
	if ($group !== null && config_get_path('gateways/' . $key) === $group_name) {
		$default_families[] = $family;
	}
}
include('head.inc');
sdwan_ui_tabs('forwarding');
if ($errors) {
	print_input_errors($errors);
} elseif ($notice !== '') {
	print_info_box($notice, 'success', false);
}
if (!$supported) {
	print_info_box(gettext('Preview mode. Binding requires the SD-WAN forwarding integration.'), 'info', false);
}
if (isset($receipt['withdrawal'])) {
	$exhausted = $receipt['attempts'] >= SDWAN_RELOAD_MAX_ATTEMPTS &&
	    time() - $receipt['requested_at'] >= SDWAN_RELOAD_RETRY_INTERVAL;
	if (sdwan_steering_withdrawal_confirmed($receipt['withdrawal'], sdwan_steering_trackers($bindings_by_group), $rules)) {
		print_info_box(gettext('Active PF rules confirmed the forwarding withdrawal.'), 'success', false);
	} else {
		print_info_box($exhausted ?
		    gettext('Forwarding withdrawal remains unconfirmed. Automatic retries exhausted. Review Status > Filter Reload.') :
		    gettext('Forwarding withdrawal pending. Waiting for active PF confirmation.'), 'warning', false);
	}
}
$policy_options = ['' => gettext('Select a policy')];
foreach ($policy_names as $name) {
	$policy_options[sdwan_ui_choice($name)] = $name;
}
$group_options = ['' => gettext('Select a gateway group')];
foreach ($groups_by_name as $item) {
	$is_default = in_array($item['name'], [config_get_path('gateways/defaultgw4'), config_get_path('gateways/defaultgw6')], true);
	$group_options[sdwan_ui_choice($item['name'])] = $is_default
	    ? sprintf(gettext('%s (system default, preview only)'), $item['name']) : $item['name'];
}
sdwan_ui_filter('/sdwan/forwarding.php', [
	'policy' => [gettext('Policy'), sdwan_ui_choice($policy_name), $policy_options],
	'group' => [gettext('Gateway Group'), sdwan_ui_choice($group_name), $group_options],
], gettext('Preview'), (bool)($policy_names && $groups_by_name));
if (!$policy_names || !$groups_by_name) {
	print_info_box(gettext('A forwarding preview requires an SD-WAN policy and a native gateway group.'), 'info', false);
}
if ($preview !== null):
	$expansion = $preview['expansion'] ?? null;
	if (isset($expansion['added'])) {
		print_info_box(gettext('The group has additional gateways. New connections can be blocked until the updated binding is approved and verified in PF.'), 'warning', false);
	} elseif ($preview['errors']) {
		print_input_errors($preview['errors']);
	}
?>
<div class="panel panel-default">
	<div class="panel-heading"><h2 class="panel-title"><?=sdwan_ui_escape($group_name === '' ? gettext('Gateway Group') : sprintf(gettext('Gateway Group %s'), $group_name))?></h2></div>
	<div class="panel-body">
		<div class="container-fluid">
		<dl class="dl-horizontal">
			<dt><?=gettext('Recommendation')?></dt><dd><?=sdwan_ui_escape($gateway_name ?? gettext('No current eligible gateway'))?></dd>
			<dt><?=gettext('Bound policy')?></dt><dd><?=sdwan_ui_escape($binding['policy'] ?? gettext('None'))?></dd>
			<?php if ($binding !== null): ?>
			<dt><?=gettext('Selected gateways')?></dt><dd><?=sdwan_ui_escape($target ?? gettext('No current target'))?></dd>
			<dt><?=gettext('Active filter')?></dt><dd><?=sdwan_ui_escape($pf_labels[$filter_status])?></dd>
			<?php if ($filter_status === 'applied' && !empty($steering['degraded'])): ?>
			<dt><?=gettext('Degradation hold')?></dt><dd><?=sdwan_ui_escape(implode(', ', array_keys($steering['degraded'])))?></dd>
			<?php endif; ?>
			<?php if ($target !== null && !empty($steering['recovering'])): ?>
			<dt><?=gettext('Recovery hold')?></dt><dd><?=sdwan_ui_escape(implode(', ', array_keys($steering['recovering'])))?></dd>
			<?php endif; ?>
			<?php endif; ?>
			<?php if ($default_families): ?>
			<dt><?=gettext('Default gateway')?></dt><dd><?=sdwan_ui_escape(implode(', ', $default_families))?></dd>
			<?php endif; ?>
		</dl>
		<?php if ($can_reconnect && $filter_status === 'applied' && $binding['policy'] === $policy_name):
			$choice_pool = $steering['pool'] ?? [$steering['gateway']];
			$reconnect_revision = sdwan_steering_revision();
			foreach (array_diff($binding['gateways'], $choice_pool) as $name):
				$reason = $sample['policies'][$policy_name]['candidates'][$member_names[$name] ?? ''] ?? null;
				if ($reason === null || $reason === 'Eligible') {
					continue;
				}
		?>
		<form method="post" action="/sdwan/forwarding.php" class="action-buttons">
			<input type="hidden" name="policy" value="<?=sdwan_ui_escape($policy_name)?>">
			<input type="hidden" name="group" value="<?=sdwan_ui_escape($group_name)?>">
			<input type="hidden" name="gateway" value="<?=sdwan_ui_escape($name)?>">
			<input type="hidden" name="revision" value="<?=sdwan_ui_escape($reconnect_revision)?>">
			<button type="submit" name="action" value="reconnect" class="btn btn-default btn-sm"><?=sdwan_ui_escape(sprintf(
			    gettext('Reconnect sessions on %s'), $name))?></button>
			<span class="help-block"><?=gettext('Interrupts matching sessions so clients can reconnect through an eligible gateway.')?></span>
		</form>
		<?php endforeach; endif; ?>
		<?php if (!$preview['errors'] && $preview['binding'] !== null): ?>
		<p><i class="fa-solid fa-check fa-fw text-success" aria-hidden="true"></i>
			<?=sdwan_ui_escape(sprintf(gettext('The policy matches the native group. Ingress rules in scope: %d.'), count($preview['binding']['trackers'])))?></p>
		<?php endif; ?>
		</div>
		<?php if ($group !== null): ?>
		<div class="table-responsive"><table class="table table-striped table-hover table-condensed">
			<thead><tr><th><?=gettext('Native gateway')?></th><th><?=gettext('Configured tier')?></th><th><?=gettext('SD-WAN member')?></th></tr></thead><tbody>
			<?php foreach (is_array($group['item'] ?? null) ? $group['item'] : [] as $item):
				if (!is_string($item)) {
					continue;
				}
				[$name, $tier] = array_pad(explode('|', $item, 3), 2, '');
				$member = $member_names[$name] ?? null;
				$issue = sdwan_ui_gateway_config_issue($name, $inventory);
			?><tr><td><?=sdwan_ui_escape($name)?></td><td><?=sdwan_ui_escape($tier)?></td>
				<td><?php if ($member !== null): ?>
					<?=sdwan_ui_escape($policy_members && !in_array($member, $policy_members, true) ?
					    sprintf(gettext('%s (not in policy)'), $member) : $member)?>
				<?php elseif ($issue !== null): ?>
					<?=sdwan_ui_escape($issue)?>
				<?php elseif (isAllowedPage('/sdwan/members.php')): ?>
					<a href="<?=sdwan_ui_escape(sdwan_ui_add_member_url($name))?>"><?=gettext('Add member')?></a>
				<?php else: ?>
					<?=gettext('No member')?>
				<?php endif; ?></td>
			</tr><?php endforeach; ?>
			</tbody>
		</table></div>
		<?php endif; ?>
	</div>
</div>
<?php if ($group !== null): ?>
<div class="panel panel-default">
	<div class="panel-heading"><h2 class="panel-title"><?=gettext('Firewall Rules')?></h2></div>
	<div class="panel-body">
		<div class="table-responsive" tabindex="0" role="region" aria-label="<?=gettext('Firewall Rules')?>"><table class="table table-striped table-hover table-condensed">
			<thead><tr><th scope="col"><?=gettext('Rule tracker')?></th><th><?=gettext('Interface')?></th><th><?=gettext('Description')?></th><th><?=gettext('State')?></th><th><?=gettext('No eligible gateway')?></th></tr></thead><tbody>
			<?php foreach ($native_rules as $rule):
				$tracker = (string)($rule['tracker'] ?? '');
				$log_url = '/status_logs_filter.php?filterlogentries_submit=1&filterlogentries_tracker=' . rawurlencode($tracker);
			?><tr>
				<td><?php if ($tracker !== '' && isset($rule['log']) && isAllowedPage($log_url)): ?>
					<a href="<?=sdwan_ui_escape($log_url)?>" title="<?=gettext('View logged packets for this rule')?>"><?=sdwan_ui_escape($tracker)?></a>
				<?php else: ?><?=sdwan_ui_escape($tracker !== '' ? $tracker : '—')?><?php endif; ?></td>
				<td><?=sdwan_ui_escape($rule['interface'] ?? '—')?></td>
				<td><?=sdwan_ui_escape($rule['descr'] ?? '')?></td>
				<td><?=isset($rule['disabled']) ? gettext('Disabled') : gettext('Enabled')?></td>
				<td><?php $guard = $preview['rule_pairs'][$tracker] ?? $expansion['rule_pairs'][$tracker] ?? null; ?>
					<?=sdwan_ui_escape($guard === null ? gettext('Guard not verified') : sprintf(
					    $guard['action'] === 'reject' ? gettext('Reject · rule %s') : gettext('Block · rule %s'), $guard['guard']))?>
				</td>
			</tr><?php endforeach;
			if (!$native_rules) {
				sdwan_ui_empty(gettext('No configured firewall rule references this group.'), 5);
			}
			?></tbody>
		</table></div>
		<div class="container-fluid"><p class="help-block"><?=gettext('Review rule order and local or VPN exceptions on the ingress interface.')?></p></div>
	</div>
</div>
<?php endif;
if (!empty($expansion['errors'])) {
	$details = array_diff($expansion['errors'], $errors, $preview['errors']);
	if ($details) {
		print_input_errors(array_values($details));
	}
}
if (isset($expansion['added'])): ?>
<div class="panel panel-default">
	<div class="panel-heading"><h2 class="panel-title"><?=sdwan_ui_escape(sprintf(
	    gettext('Add gateways to policy %s'), $policy_name))?></h2></div>
	<div class="panel-body"><div class="container-fluid">
		<ul>
		<?php foreach ($expansion['added'] as $member): ?>
			<li><?=sdwan_ui_escape(sprintf(gettext('%s (%s), cost %s'), $member['name'], $member['gateway'], $member['cost']))?></li>
		<?php endforeach; ?>
		</ul>
		<p><?=gettext('These members will follow the current members in policy order. Approval updates the policy and binding together and reloads the firewall rules. Verify the active filter before relying on the new paths.')?></p>
		<p><?=$expansion['reconnect'] ? gettext('Automatic session reconnection is enabled for this policy.') :
		    gettext('The package will keep the current session settings. Native state handling still applies during the reload.')?></p>
		<?php $approval_error = sdwan_steering_approval_error();
		if ($approval_error === null): ?>
		<form method="post" action="/sdwan/forwarding.php" class="action-buttons">
			<input type="hidden" name="policy" value="<?=sdwan_ui_escape($policy_name)?>">
			<input type="hidden" name="group" value="<?=sdwan_ui_escape($group_name)?>">
			<input type="hidden" name="revision" value="<?=sdwan_ui_escape($preview['revision'])?>">
			<div class="checkbox"><label><input type="checkbox" name="confirm_expand" value="1" required>
				<?=sdwan_ui_escape(sprintf(gettext('I approve the listed gateways for group %s.'), $group_name))?></label></div>
			<button type="submit" class="btn btn-primary btn-sm" name="action" value="expand"><?=gettext('Approve additional gateways')?></button>
		</form>
		<?php elseif (!in_array($approval_error, $errors, true)):
			print_info_box(sdwan_ui_escape($approval_error), 'warning', false);
		endif; ?>
	</div></div>
</div>
<?php
endif;
if ($supported && $native_edit && $binding === null && !$preview['errors'] && $preview['binding'] !== null):
	$approval_error = sdwan_steering_approval_error();
	if ($approval_error !== null):
		print_info_box(sdwan_ui_escape($approval_error), 'warning', false);
	else: ?>
		<p class="help-block"><?=gettext('Experimental forwarding. Verify the active firewall rules after binding.')?></p>
		<form method="post" action="/sdwan/forwarding.php" class="action-buttons">
			<input type="hidden" name="policy" value="<?=sdwan_ui_escape($policy_name)?>">
			<input type="hidden" name="group" value="<?=sdwan_ui_escape($group_name)?>">
			<input type="hidden" name="revision" value="<?=sdwan_ui_escape($preview['revision'])?>">
			<button type="submit" class="btn btn-primary btn-sm" name="action" value="bind"><i class="fa-solid fa-link icon-embed-btn" aria-hidden="true"></i> <?=gettext('Bind policy to this group')?></button>
		</form>
	<?php endif;
endif;
endif;
if ($bindings_by_group):
	sdwan_ui_row_actions();
	?>
<div class="panel panel-default">
	<div class="panel-heading"><h2 class="panel-title"><?=gettext('Configured bindings')?></h2></div>
	<div class="panel-body">
	<div class="table-responsive"><table class="table table-striped table-hover table-condensed">
		<thead><tr><th scope="col"><?=gettext('Gateway Group')?></th><th scope="col"><?=gettext('Policy')?></th><th scope="col"><?=gettext('Actions')?></th></tr></thead><tbody>
		<?php
		$revision = $native_edit ? sdwan_steering_revision() : '';
		$native = $native_edit ? sdwan_steering_native() : [];
		foreach ($bindings_by_group as $item):
			$withdrawal_errors = $native_edit ? sdwan_steering_withdrawal_errors($item, $native) : [];
		?>
		<tr><td><a href="<?=sdwan_ui_escape('/sdwan/forwarding.php?' . http_build_query(['group' => $item['group'], 'policy' => $item['policy']]))?>"><?=sdwan_ui_escape($item['group'])?></a></td><td><?=sdwan_ui_escape($item['policy'])?></td>
		<td><?php if ($withdrawal_errors): ?>
		<?php foreach ($withdrawal_errors as $error): ?><span class="help-block"><?=sdwan_ui_escape($error)?></span><?php endforeach; ?>
		<?php elseif ($native_edit): ?>
		<form method="post" action="/sdwan/forwarding.php" class="form-inline">
			<input type="hidden" name="group" value="<?=sdwan_ui_escape($item['group'])?>">
			<input type="hidden" name="policy" value="<?=sdwan_ui_escape($item['policy'])?>">
			<input type="hidden" name="revision" value="<?=sdwan_ui_escape($revision)?>">
			<button type="submit" class="btn btn-link fa-solid fa-trash-can sdwan-row-action" name="action" value="unbind"
			    title="<?=gettext('Remove binding')?>" aria-label="<?=gettext('Remove binding')?>"></button>
			<?php if (!$supported): ?><span class="help-block"><?=gettext('Clear the saved binding. Verify the active rules in pfSense before assuming native forwarding has resumed.')?></span><?php endif; ?>
		</form><?php else: ?>—<?php endif; ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table></div>
	</div>
</div>
<?php endif;
if (!$bindings_by_group && $native_edit): ?>
<style>
.sdwan-forwarding-setup > summary { display: list-item; list-style-position: inside; cursor: pointer; }
</style>
<details class="panel panel-default sdwan-forwarding-setup">
	<summary class="panel-heading"><span class="panel-title"><?=gettext('Set up forwarding')?></span></summary>
	<div class="panel-body">
		<ol>
			<li><?=gettext('Configure members, a performance SLA and a policy.')?></li>
			<li><a href="/system_gateway_groups.php"><?=gettext('Gateway Groups')?></a> · <?=gettext('Create a dedicated group with the same gateways as the policy.')?></li>
			<li><a href="/firewall_rules.php"><?=gettext('Firewall Rules')?></a> · <?=gettext('Keep local and VPN exceptions first. Assign the group to the ingress pass rule and place a block or reject with the same match directly below it.')?></li>
			<li><?=gettext('Preview the policy and group above. Review the matching rules and bind the policy when the checks pass.')?></li>
		</ol>
	</div>
</details>
<?php endif;
sdwan_ui_actions([
	'/system_gateway_groups.php' => [gettext('Gateway Groups'), 'fa-network-wired'],
	'/firewall_rules.php' => [gettext('Firewall Rules'), 'fa-list'],
	'/diag_packet_capture.php' => [gettext('Packet Capture'), 'fa-magnifying-glass'],
]);
include('foot.inc');
