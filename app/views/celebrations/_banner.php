<?php /** Birthday and holiday wishes banner + once-per-day popup. Expects: $birthdays_today, $upcoming_holidays */
include __DIR__ . '/_festival.php';
$holidayToday = array_values(array_filter($upcoming_holidays ?? [], fn($o) => (int) ($o->days ?? -1) === 0));
$holidayTomorrow = array_values(array_filter($upcoming_holidays ?? [], fn($o) => (int) ($o->days ?? -1) === 1));
$hasBirthdays = !empty($birthdays_today);
$hasHolidays = !empty($holidayToday) || !empty($holidayTomorrow);
if (!$hasBirthdays && !$hasHolidays) { return; }
?>
<link href="<?php echo URLROOT; ?>/assets/css/celebrations.css?v=1.0.1" rel="stylesheet">
<?php if ($hasBirthdays):
    $celMe = (int) ($_SESSION['user_id'] ?? 0);
    $celMine = (bool) array_filter($birthdays_today, fn($b) => $b->user_id === $celMe);
    $celOthers = array_map(fn($b) => $b->name, array_filter($birthdays_today, fn($b) => $b->user_id !== $celMe));
    $celLast = count($celOthers) > 1 ? array_pop($celOthers) : null;
    $celNames = htmlspecialchars(implode(', ', $celOthers) . ($celLast !== null ? " and {$celLast}" : ''));
?>
<section class="cel-banner" aria-label="Birthday wishes">
    <?php for ($i = 0; $i < 14; $i++): ?><span class="cel-confetti" aria-hidden="true"></span><?php endfor; ?>
    <span class="cel-cake" aria-hidden="true"><i class="fa-solid fa-cake-candles"></i></span>
    <div>
        <?php if ($celMine): ?>
            <h2>Today We Celebrate You, <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'you'); ?>!</h2>
            <p>Happy birthday! Wishing you a wonderful day and a great year ahead.<?php echo $celNames !== '' ? " You share it with {$celNames}." : ''; ?></p>
        <?php else: ?>
            <h2>Today We Celebrate <?php echo $celNames; ?>!</h2>
            <p>Happy birthday! Join us in wishing them a wonderful day and a great year ahead.</p>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($hasHolidays):
    $popupCards = [];
    foreach ($holidayToday as $hObj):
        $hName = htmlspecialchars($hObj->holiday_name);
        $isXmas = stripos($hObj->holiday_name, 'christmas') !== false;
        $icon = $isXmas ? 'fa-tree' : 'fa-champagne-glasses';
        $popupCards[] = ['title' => "Happy {$hName}!", 'sub' => "Today (" . date('l, j M Y', strtotime($hObj->holiday_date)) . ") is a company holiday. Wishing everyone a wonderful {$hName}!", 'icon' => $icon, 'key' => 'today-' . $hObj->holiday_date];
        if (!empty($festivals_today)) { continue; } // The festival banner already says it is a holiday.
?>
<section class="cel-banner cel-holiday-banner" aria-label="Holiday wishes">
    <?php for ($i = 0; $i < 14; $i++): ?><span class="cel-confetti" aria-hidden="true"></span><?php endfor; ?>
    <span class="cel-cake" aria-hidden="true"><i class="fa-solid <?php echo $icon; ?>"></i></span>
    <div>
        <h2>Happy <?php echo $hName; ?>!</h2>
        <p>Today (<?php echo date('l, j M Y', strtotime($hObj->holiday_date)); ?>) is a company holiday. Wishing everyone a joyful <?php echo $hName; ?>!</p>
    </div>
</section>
<?php endforeach;
    foreach ($holidayTomorrow as $hObj):
        $hName = htmlspecialchars($hObj->holiday_name);
        $isXmas = stripos($hObj->holiday_name, 'christmas') !== false;
        $icon = $isXmas ? 'fa-tree' : 'fa-umbrella-beach';
        $title = $isXmas ? "Merry Christmas in Advance — Tomorrow is {$hName}!" : "Tomorrow is a Holiday — {$hName}!";
        $sub = "Tomorrow (" . date('l, j M Y', strtotime($hObj->holiday_date)) . ") is a company holiday for {$hName}. Wishing everyone a wonderful {$hName}!";
        $popupCards[] = ['title' => $title, 'sub' => $sub, 'icon' => $icon, 'key' => 'tmrw-' . $hObj->holiday_date];
?>
<section class="cel-banner cel-holiday-banner" aria-label="Tomorrow holiday wishes">
    <?php for ($i = 0; $i < 14; $i++): ?><span class="cel-confetti" aria-hidden="true"></span><?php endfor; ?>
    <span class="cel-cake" aria-hidden="true"><i class="fa-solid <?php echo $icon; ?>"></i></span>
    <div>
        <h2><?php echo $title; ?></h2>
        <p><?php echo $sub; ?></p>
    </div>
</section>
<?php endforeach;
    $firstPop = $popupCards[0] ?? null;
    if ($firstPop):
?>
<div class="modal fade" id="cel-holiday-popup" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 overflow-hidden" style="border-radius:18px;">
            <div class="cel-banner cel-holiday-banner mb-0" style="border-radius:0; flex-direction:column; text-align:center; padding:2rem 1.75rem;">
                <?php for ($i = 0; $i < 14; $i++): ?><span class="cel-confetti" aria-hidden="true"></span><?php endfor; ?>
                <span class="cel-cake" style="font-size:3rem;" aria-hidden="true"><i class="fa-solid <?php echo $firstPop['icon']; ?>"></i></span>
                <div>
                    <h2 style="font-size:1.45rem;"><?php echo $firstPop['title']; ?></h2>
                    <p class="mt-2"><?php echo $firstPop['sub']; ?></p>
                </div>
                <button type="button" class="btn btn-light fw-bold px-4 mt-2" data-bs-dismiss="modal" style="border-radius:999px; position:relative;">Thank you!</button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const key = 'raptor_cel_pop_<?php echo htmlspecialchars($firstPop['key'], ENT_QUOTES); ?>';
    const el = document.getElementById('cel-holiday-popup');
    if (el && window.bootstrap && !sessionStorage.getItem(key)) {
        sessionStorage.setItem(key, '1');
        bootstrap.Modal.getOrCreateInstance(el).show();
    }
});
</script>
<?php endif; endif; ?>
