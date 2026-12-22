<?php
// Department / team / designation / manager / employee selects. Expects $options and $filters.
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$people = [];
foreach ($options['employees'] as $p) { $people[(int) $p->user_id] = $p->employee_name; }
foreach (['department' => ['Department', $options['departments']], 'team_id' => ['Team', $options['teams']], 'designation' => ['Designation', $options['designations']],
          'manager_id' => ['Manager', $options['managers']], 'user_id' => ['Employee', $people]] as $pfName => [$pfLabel, $pfChoices]): ?>
    <div class="col-6 col-md-2">
        <label class="att-label" for="f-<?php echo $pfName; ?>"><?php echo $pfLabel; ?></label>
        <select name="<?php echo $pfName; ?>" id="f-<?php echo $pfName; ?>" class="form-select">
            <option value="">All</option>
            <?php foreach ($pfChoices as $pfValue => $pfText): ?>
                <option value="<?php echo $h($pfValue); ?>" <?php echo (string) ($filters[$pfName] ?? '') === (string) $pfValue ? 'selected' : ''; ?>><?php echo $h($pfText); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
<?php endforeach; ?>
