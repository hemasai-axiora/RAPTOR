<?php
// Admin: role-based scoring profile configuration
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$profileName = [];
foreach ($profiles as $p) { $profileName[(int) $p->profile_id] = $p->name; }
$total = array_sum($weights);
?>
<link href="<?php echo URLROOT; ?>/assets/css/performance.css?v=1.0.0" rel="stylesheet">

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <div>
        <h3 class="perf-title mb-1">⚙️ Scoring Profiles</h3>
        <div class="perf-muted">Each department is scored on its own metrics. A user's profile is chosen in this order:
            <strong>employee override</strong> → <strong>manager / team leader role</strong> → <strong>Intern employment type</strong> → <strong>team's profile</strong> → <strong>HR role (Hiring)</strong> → <strong>default profile</strong>.</div>
    </div>
    <a href="index.php?route=performance/index" class="btn btn-outline-secondary btn-sm px-3 py-2 fw-semibold">← Back to Leaderboard</a>
</div>

<?php if (!empty($flash)): ?>
    <div class="alert alert-success py-2"><?php echo $h($flash); ?></div>
<?php endif; ?>

<?php if (empty($profiles)): ?>
    <div class="alert alert-warning">No scoring profiles found. Run <code>php bin/raptor migrate:run</code> to install migration 0107.</div>
<?php else: ?>

<!-- Profile tabs -->
<div class="perf-tabs mb-3">
    <?php foreach ($profiles as $p): ?>
        <a class="perf-tab <?php echo (int) $p->profile_id === (int) $profile_id ? 'active' : ''; ?>" href="index.php?route=performance/settings&profile=<?php echo (int) $p->profile_id; ?>">
            <?php echo $h($p->name); ?>
            <?php if ((int) $p->is_default === 1): ?><span class="perf-tab-lock">(default)</span><?php endif; ?>
            <?php if ((int) $p->is_manager === 1): ?><i class="fa-solid fa-lock perf-tab-lock" title="Visible to admins only"></i><?php endif; ?>
        </a>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <!-- Weights for selected profile -->
    <div class="col-xl-5">
        <div class="perf-card">
            <h5 class="perf-title mb-1"><?php echo $h($profile->name ?? ''); ?> — metric weights</h5>
            <p class="perf-muted mb-3"><?php echo $h($profile->description ?? ''); ?> Set a metric to 0 to ignore it. Weights are normalised, but keeping the total at 100% makes them easy to read.</p>
            <form action="index.php?route=performance/saveProfileWeights" method="POST" id="perfWeightsForm">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="profile_id" value="<?php echo (int) $profile_id; ?>">
                <?php foreach ($component_meta as $key => [$label, $icon, $desc]): ?>
                    <div class="mb-2">
                        <label class="form-label mb-0 fw-semibold small" for="w_<?php echo $h($key); ?>"><?php echo $icon; ?> <?php echo $h($label); ?></label>
                        <div class="perf-muted mb-1"><?php echo $h($desc); ?></div>
                        <div class="input-group input-group-sm">
                            <input type="number" step="0.01" min="0" max="100" id="w_<?php echo $h($key); ?>" name="weights[<?php echo $h($key); ?>]"
                                   value="<?php echo $h(number_format((float) ($weights[$key] ?? 0), 2, '.', '')); ?>" class="form-control font-monospace perf-weight-input">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                <?php endforeach; ?>
                <div class="d-flex justify-content-between align-items-center my-3">
                    <span class="perf-muted">Total</span>
                    <span id="perfWeightTotal" class="perf-weight-total <?php echo abs($total - 100) < 0.01 ? 'ok' : 'off'; ?>"><?php echo number_format($total, 2); ?>%</span>
                </div>
                <button type="submit" class="btn btn-primary w-100 fw-semibold">💾 Save <?php echo $h($profile->name ?? ''); ?> Weights</button>
            </form>
        </div>
    </div>

    <div class="col-xl-7">
        <!-- Team → profile -->
        <div class="perf-card mb-4" id="teams">
            <h5 class="perf-title mb-1">👥 Team scoring profiles</h5>
            <p class="perf-muted mb-3">Everyone on a team is scored with the team's profile, unless they are a manager, an intern, or have an override below.</p>
            <form action="index.php?route=performance/assignTeams" method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="return_profile" value="<?php echo (int) $profile_id; ?>">
                <table class="table table-dark align-middle mb-3">
                    <thead><tr class="perf-muted"><th>Team</th><th>Members</th><th>Scoring profile</th></tr></thead>
                    <tbody>
                    <?php if (empty($teams)): ?>
                        <tr><td colspan="3" class="perf-muted text-center">No teams found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($teams as $t): ?>
                        <tr>
                            <td class="fw-semibold"><?php echo $h($t->name); ?></td>
                            <td><?php echo (int) $t->member_count; ?></td>
                            <td>
                                <select name="teams[<?php echo (int) $t->team_id; ?>]" class="form-select form-select-sm">
                                    <option value="">Default profile</option>
                                    <?php foreach ($profiles as $p): if ((int) $p->is_manager === 1) { continue; } ?>
                                        <option value="<?php echo (int) $p->profile_id; ?>" <?php echo (int) $t->scoring_profile_id === (int) $p->profile_id ? 'selected' : ''; ?>><?php echo $h($p->name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold">💾 Save Team Profiles</button>
            </form>
        </div>

        <!-- Employee overrides -->
        <div class="perf-card" id="employees">
            <h5 class="perf-title mb-1">👤 Employee overrides</h5>
            <p class="perf-muted mb-3">Pin a person to a specific profile (e.g. a recruiter sitting in another team). "Automatic" uses the order shown at the top of this page.</p>
            <form action="index.php?route=performance/assignEmployees" method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <input type="hidden" name="return_profile" value="<?php echo (int) $profile_id; ?>">
                <div class="table-responsive">
                    <table class="table table-dark align-middle mb-3">
                        <thead><tr class="perf-muted"><th>Employee</th><th>Role</th><th>Team</th><th>Currently scored as</th><th>Override</th></tr></thead>
                        <tbody>
                        <?php foreach ($employees as $e): ?>
                            <tr>
                                <td class="fw-semibold"><?php echo $h($e->name); ?><?php if (strcasecmp((string) $e->employment_type, 'Intern') === 0): ?> <span class="perf-muted">(Intern)</span><?php endif; ?></td>
                                <td class="perf-muted"><?php echo $h(str_replace('_', ' ', $e->role_name)); ?></td>
                                <td class="perf-muted"><?php echo $h($e->team_name ?: '—'); ?></td>
                                <td><span class="perf-badge perf-badge-profile"><?php echo $h($profileName[(int) $e->resolved_profile_id] ?? '—'); ?></span></td>
                                <td>
                                    <select name="overrides[<?php echo (int) $e->user_id; ?>]" class="form-select form-select-sm">
                                        <option value="">Automatic</option>
                                        <?php foreach ($profiles as $p): ?>
                                            <option value="<?php echo (int) $p->profile_id; ?>" <?php echo (int) $e->override_profile_id === (int) $p->profile_id ? 'selected' : ''; ?>><?php echo $h($p->name); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="perf-muted">Overrides are stored on the employee record; users without an employee record always use automatic assignment.</p>
                <button type="submit" class="btn btn-outline-primary btn-sm fw-semibold">💾 Save Overrides</button>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    var inputs = document.querySelectorAll('.perf-weight-input');
    var out = document.getElementById('perfWeightTotal');
    function update() {
        var t = 0;
        inputs.forEach(function (i) { t += parseFloat(i.value) || 0; });
        out.textContent = t.toFixed(2) + '%';
        out.classList.toggle('ok', Math.abs(t - 100) < 0.01);
        out.classList.toggle('off', Math.abs(t - 100) >= 0.01);
    }
    inputs.forEach(function (i) { i.addEventListener('input', update); });
})();
</script>
<?php endif; ?>
