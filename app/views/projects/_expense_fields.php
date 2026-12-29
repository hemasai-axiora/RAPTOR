<?php
/**
 * Fields shared by every expense form. Expects $exId (unique id prefix) and $exRow (object being changed, or null).
 * The surrounding form adds the CSRF field, the project choice and the dates.
 */
$exVal = fn(string $k) => htmlspecialchars((string) ($exRow->$k ?? ''));
?>
<div class="col-md-4"><label class="ts-label" for="<?php echo $exId; ?>-title">What for</label><input class="form-control form-control-sm" id="<?php echo $exId; ?>-title" name="title" maxlength="150" required value="<?php echo $exVal('title'); ?>"></div>
<div class="col-md-3"><label class="ts-label" for="<?php echo $exId; ?>-cat">Category</label>
    <select class="form-select form-select-sm" id="<?php echo $exId; ?>-cat" name="category" required>
        <?php foreach (ProjectCostService::CATEGORIES as $exK => $exL): ?>
            <option value="<?php echo $exK; ?>" title="<?php echo ProjectCostService::CATEGORY_HINTS[$exK]; ?>" <?php echo ($exRow->category ?? '') === $exK ? 'selected' : ''; ?>><?php echo $exL; ?></option>
        <?php endforeach; ?>
    </select>
</div>
<div class="col-6 col-md-2"><label class="ts-label" for="<?php echo $exId; ?>-amt">Amount (₹)</label><input class="form-control form-control-sm" id="<?php echo $exId; ?>-amt" name="amount" inputmode="decimal" required value="<?php echo $exVal('amount'); ?>"></div>
<div class="col-6 col-md-3"><label class="ts-label" for="<?php echo $exId; ?>-ven">Paid to</label><input class="form-control form-control-sm" id="<?php echo $exId; ?>-ven" name="vendor" maxlength="150" value="<?php echo $exVal('vendor'); ?>"></div>
