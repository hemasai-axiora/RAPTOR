<?php
/**
 * Migration 0111 — Festival & Wishes Management
 *
 *  - festivals:        one row per festival, with the rule that gives its date each year
 *  - festival_dates:   the date in one year; calculated for rule-based festivals, entered by an admin for the rest
 *  - wish_templates, festival_posters, wishes, wish_deliveries
 *  - permissions wishes.view / wishes.manage (HR) and wishes.approve (admin)
 *
 * Seeded from Raptor_2027_Festival_Wishes_Import.xlsx, plus fixed-date occasions that need no yearly checking.
 * Dates that depend on the moon or a Panchang start unconfirmed: nothing is shown or sent until an admin confirms them.
 * The seed only adds missing rows, so later changes by an admin are never undone.
 * Rollback: migrations/rollbacks/rollback_0111_festival_wishes.sql
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

$db->exec("CREATE TABLE IF NOT EXISTS wish_templates (
    template_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(40) NOT NULL,
    name VARCHAR(100) NOT NULL,
    subject VARCHAR(150) NOT NULL,
    body TEXT NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wt_code (code)
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS festivals (
    festival_id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(60) NOT NULL,
    name VARCHAR(120) NOT NULL,
    greeting VARCHAR(120) NOT NULL COMMENT 'Headline, e.g. Eid Mubarak',
    category VARCHAR(60) NOT NULL,
    region VARCHAR(100) NOT NULL DEFAULT 'India',
    date_rule VARCHAR(20) NOT NULL DEFAULT 'variable' COMMENT 'fixed:MM-DD, nth:month-weekday-n, easter:offset or variable',
    date_note VARCHAR(150) NULL,
    theme VARCHAR(20) NOT NULL DEFAULT 'confetti' COMMENT 'Animation scene',
    template_id INT NULL,
    send_time TIME NOT NULL DEFAULT '09:00:00',
    show_in_app TINYINT(1) NOT NULL DEFAULT 1,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    auto_send TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Standing approval to greet every year',
    auto_audiences VARCHAR(60) NOT NULL DEFAULT 'employees',
    auto_channels VARCHAR(60) NOT NULL DEFAULT 'email,in_app',
    auto_approved_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fest_code (code),
    CONSTRAINT fk_fest_template FOREIGN KEY (template_id) REFERENCES wish_templates (template_id) ON DELETE SET NULL
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS festival_dates (
    festival_date_id INT AUTO_INCREMENT PRIMARY KEY,
    festival_id INT NOT NULL,
    year SMALLINT NOT NULL,
    festival_date DATE NOT NULL,
    is_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_fd_year (festival_id, year),
    KEY idx_fd_date (festival_date),
    CONSTRAINT fk_fd_festival FOREIGN KEY (festival_id) REFERENCES festivals (festival_id)
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS festival_posters (
    poster_id INT AUTO_INCREMENT PRIMARY KEY,
    festival_id INT NULL COMMENT 'NULL = any festival',
    title VARCHAR(100) NOT NULL,
    storage_key VARCHAR(120) NOT NULL,
    is_archived TINYINT(1) NOT NULL DEFAULT 0,
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_fp_festival FOREIGN KEY (festival_id) REFERENCES festivals (festival_id)
) {$engine}");

$db->exec("CREATE TABLE IF NOT EXISTS wishes (
    wish_id INT AUTO_INCREMENT PRIMARY KEY,
    festival_date_id INT NOT NULL,
    auto_key TINYINT NULL COMMENT '1 = prepared automatically; at most one per festival and year',
    audiences VARCHAR(60) NOT NULL,
    channels VARCHAR(60) NOT NULL,
    subject VARCHAR(150) NOT NULL,
    body TEXT NOT NULL,
    poster_id INT NULL,
    whatsapp_template_id INT NULL,
    advance_days TINYINT NOT NULL DEFAULT 0,
    send_time TIME NOT NULL DEFAULT '09:00:00',
    send_at DATETIME NOT NULL,
    status ENUM('draft','approved','sending','sent','missed','cancelled') NOT NULL DEFAULT 'draft',
    created_by INT NULL,
    approved_by INT NULL,
    approved_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_wish_auto (festival_date_id, auto_key),
    KEY idx_wish_due (status, send_at),
    CONSTRAINT fk_wish_date FOREIGN KEY (festival_date_id) REFERENCES festival_dates (festival_date_id),
    CONSTRAINT fk_wish_poster FOREIGN KEY (poster_id) REFERENCES festival_posters (poster_id) ON DELETE SET NULL
) {$engine}");

// The unique key is what stops anyone being greeted twice for one festival on one channel.
$db->exec("CREATE TABLE IF NOT EXISTS wish_deliveries (
    delivery_id BIGINT AUTO_INCREMENT PRIMARY KEY,
    wish_id INT NOT NULL,
    festival_date_id INT NOT NULL,
    channel ENUM('email','whatsapp','in_app') NOT NULL,
    audience ENUM('employees','clients','customers') NOT NULL,
    recipient_name VARCHAR(150) NOT NULL,
    address VARCHAR(190) NOT NULL COMMENT 'Email, phone, or user id for in_app',
    token CHAR(32) NOT NULL,
    status ENUM('pending','sending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
    attempts TINYINT NOT NULL DEFAULT 0,
    not_before DATETIME NULL,
    detail VARCHAR(255) NULL,
    updated_at DATETIME NULL,
    UNIQUE KEY uq_wd_once (festival_date_id, channel, address),
    UNIQUE KEY uq_wd_token (token),
    KEY idx_wd_queue (status, channel, audience),
    CONSTRAINT fk_wd_wish FOREIGN KEY (wish_id) REFERENCES wishes (wish_id),
    CONSTRAINT fk_wd_date FOREIGN KEY (festival_date_id) REFERENCES festival_dates (festival_date_id)
) {$engine}");

// ─── Templates: the workbook's nine, then more ─────────────────────────────
$addTemplate = $db->prepare('INSERT IGNORE INTO wish_templates (code, name, subject, body) VALUES (?,?,?,?)');
foreach ([
    ['NEW_YEAR', 'New Year', 'Happy New Year from {company_name}', 'Happy New Year! Wishing you happiness, good health, success and new opportunities throughout the year.'],
    ['FESTIVAL_GENERIC', 'Festival (general)', '{festival} wishes from {company_name}', 'Warm wishes on the occasion of {festival}. May this celebration bring happiness, peace and prosperity to you and your family.'],
    ['NATIONAL_DAY', 'National day', '{festival} wishes from {company_name}', 'Warm wishes on {festival}. Let us celebrate the values that bring us together and make our nation stronger.'],
    ['RELIGIOUS', 'Religious festival', '{festival} wishes from {company_name}', 'May the blessings of {festival} bring peace, hope and happiness to you and your loved ones. Best wishes.'],
    ['MOTHERS_DAY', "Mother's Day", "Happy Mother's Day", "Wishing all mothers a very Happy Mother's Day. Thank you for your endless love, strength and care."],
    ['FATHERS_DAY', "Father's Day", "Happy Father's Day", "Happy Father's Day! Celebrating the guidance, support and care of fathers and father figures."],
    ['TEACHERS_DAY', "Teachers' Day", "Happy Teachers' Day", "Happy Teachers' Day! Thank you to all teachers for inspiring, guiding and shaping brighter futures."],
    ['CHRISTMAS', 'Christmas', 'Merry Christmas from {company_name}', 'Merry Christmas! May your home be filled with peace, joy, love and warmth this festive season.'],
    ['EID', 'Eid', 'Eid Mubarak from {company_name}', 'Eid Mubarak! May this special occasion bring peace, happiness and prosperity to you and your family.'],
    ['DIWALI', 'Festival of lights', '{festival} wishes from {company_name}', 'May the lamps of {festival} light your home with joy, good health and prosperity. Warm wishes to you and your family.'],
    ['HOLI', 'Holi', 'Wishing you a colourful Holi', 'Happy Holi! May your days be as bright and joyful as the colours of the festival.'],
    ['HARVEST', 'Harvest festival', '{festival} wishes from {company_name}', 'Happy {festival}! May this harvest season fill your home with warmth, plenty and good cheer.'],
    ['REGIONAL_NEW_YEAR', 'Regional new year', '{festival} wishes from {company_name}', 'Warm {festival} wishes! May the new year ahead bring you good health, fresh beginnings and success.'],
    ['SIBLINGS', 'Brothers and sisters', '{festival} wishes from {company_name}', 'Happy {festival}! Celebrating the bond of love, care and trust between brothers and sisters.'],
    ['EASTER', 'Easter', 'Happy Easter from {company_name}', 'Happy Easter! Wishing you and your family renewed hope, peace and joy.'],
    ['REFLECTION', 'Solemn observance', 'Thinking of you on {festival}', 'On {festival}, we join you in quiet reflection and wish you and your family peace and strength.'],
    ['REMEMBRANCE', 'Remembrance', 'Remembering {festival}', 'On {festival}, we remember with gratitude the ideals and service that continue to guide our nation.'],
    ['AWARENESS', 'Awareness day', '{festival} at {company_name}', 'Today is {festival}. Small steps taken together make a lasting difference. Thank you for being part of it.'],
    ['APPRECIATION', 'Appreciation day', 'Happy {festival}', 'Happy {festival}! Thank you for the dedication, skill and heart you bring to the world around you.'],
] as $t) { $addTemplate->execute($t); }
$templates = $db->query('SELECT code, template_id FROM wish_templates')->fetchAll(PDO::FETCH_KEY_PAIR);

// ─── Festivals: code, name, greeting, category, region, rule, 2027 date (variable only), note, theme, template ───
$ap = 'Andhra Pradesh / Telangana';
$panchang = 'Panchang-based';
$local = 'Regional schedule; verify locally';
$moon = 'Tentative; moon sighting';
$workbook = [
    ['NEW_YEARS_DAY', "New Year's Day", 'Happy New Year', 'National / Global', 'India', 'fixed:01-01', null, null, 'fireworks', 'NEW_YEAR'],
    ['LOHRI', 'Lohri', 'Happy Lohri', 'Cultural', 'North India', 'variable', '01-13', 'Regional observance', 'bonfire', 'HARVEST'],
    ['BHOGI', 'Bhogi', 'Happy Bhogi', 'Hindu', 'South India / Telangana / Andhra', 'variable', '01-14', 'Regional observance', 'bonfire', 'HARVEST'],
    ['MAKAR_SANKRANTI', 'Makar Sankranti', 'Happy Makar Sankranti', 'Hindu', 'Pan-India', 'variable', '01-15', 'Panchang / regional', 'kites', 'HARVEST'],
    ['PONGAL', 'Pongal', 'Happy Pongal', 'Hindu', 'Tamil Nadu', 'variable', '01-15', 'Regional observance', 'sunrise', 'HARVEST'],
    ['KANUMA', 'Kanuma', 'Happy Kanuma', 'Hindu', $ap, 'variable', '01-16', 'Regional observance', 'kites', 'HARVEST'],
    ['REPUBLIC_DAY', 'Republic Day', 'Happy Republic Day', 'National', 'India', 'fixed:01-26', null, null, 'tricolour', 'NATIONAL_DAY'],
    ['VASANT_PANCHAMI', 'Vasant Panchami / Saraswati Puja', 'Happy Vasant Panchami', 'Hindu', 'Pan-India', 'variable', '02-11', $panchang, 'lotus', 'RELIGIOUS'],
    ['RATHA_SAPTAMI', 'Ratha Saptami', 'Ratha Saptami wishes', 'Hindu', 'Pan-India', 'variable', '02-13', $panchang, 'sunrise', 'RELIGIOUS'],
    ['MAHA_SHIVARATRI', 'Maha Shivaratri', 'Maha Shivaratri wishes', 'Hindu', 'Pan-India', 'variable', '03-06', $panchang, 'bells', 'RELIGIOUS'],
    ['EID_UL_FITR', 'Eid-ul-Fitr (Ramzan Eid)', 'Eid Mubarak', 'Islamic', 'Pan-India', 'variable', '03-10', $moon, 'crescent', 'EID'],
    ['HOLIKA_DAHAN', 'Holika Dahan', 'Holika Dahan wishes', 'Hindu', 'Pan-India', 'variable', '03-22', 'Panchang-based; regional variation possible', 'bonfire', 'RELIGIOUS'],
    ['HOLI', 'Holi', 'Happy Holi', 'Hindu / Cultural', 'Pan-India', 'variable', '03-23', 'Panchang-based; regional variation possible', 'colours', 'HOLI'],
    ['GOOD_FRIDAY', 'Good Friday', 'Good Friday', 'Christian', 'Pan-India', 'easter:-2', null, 'Two days before Easter', 'candles', 'REFLECTION'],
    ['EASTER_SUNDAY', 'Easter Sunday', 'Happy Easter', 'Christian', 'Pan-India', 'easter:0', null, 'Western Christian calendar', 'balloons', 'EASTER'],
    ['UGADI', 'Ugadi', 'Happy Ugadi', 'Hindu', 'Telangana / Andhra Pradesh / Karnataka', 'variable', '04-07', $panchang, 'garland', 'REGIONAL_NEW_YEAR'],
    ['GUDI_PADWA', 'Gudi Padwa', 'Happy Gudi Padwa', 'Hindu', 'Maharashtra / Goa', 'variable', '04-07', $panchang, 'garland', 'REGIONAL_NEW_YEAR'],
    ['BAISAKHI', 'Baisakhi', 'Happy Baisakhi', 'Cultural / Sikh', 'Punjab / North India', 'variable', '04-13', 'Usually fixed; regional calendar', 'garland', 'HARVEST'],
    ['PUTHANDU', 'Tamil New Year / Puthandu', 'Happy Puthandu', 'Cultural / Hindu', 'Tamil Nadu', 'fixed:04-14', null, 'Fixed solar-calendar date', 'garland', 'REGIONAL_NEW_YEAR'],
    ['AMBEDKAR_JAYANTI', 'Dr. B. R. Ambedkar Jayanti', 'Remembering Dr. B. R. Ambedkar', 'National', 'India', 'fixed:04-14', null, null, 'tricolour', 'REMEMBRANCE'],
    ['RAMA_NAVAMI', 'Sri Rama Navami', 'Sri Rama Navami wishes', 'Hindu', 'Pan-India', 'variable', '04-15', $panchang, 'bells', 'RELIGIOUS'],
    ['MAHAVIR_JAYANTI', 'Mahavir Jayanti', 'Mahavir Jayanti wishes', 'Jain', 'Pan-India', 'variable', '04-19', $panchang, 'lotus', 'RELIGIOUS'],
    ['LABOUR_DAY', 'May Day / Labour Day', 'Happy Labour Day', 'National / International', 'India', 'fixed:05-01', null, null, 'confetti', 'APPRECIATION'],
    ['AKSHAYA_TRITIYA', 'Akshaya Tritiya', 'Happy Akshaya Tritiya', 'Hindu / Jain', 'Pan-India', 'variable', '05-08', $panchang, 'flowers', 'RELIGIOUS'],
    ['MOTHERS_DAY', "Mother's Day", "Happy Mother's Day", 'International', 'India', 'nth:5-0-2', null, 'Second Sunday in May', 'hearts', 'MOTHERS_DAY'],
    ['EID_UL_ADHA', 'Eid-ul-Adha / Bakrid', 'Eid-ul-Adha Mubarak', 'Islamic', 'Pan-India', 'variable', '05-17', $moon, 'crescent', 'EID'],
    ['BUDDHA_PURNIMA', 'Buddha Purnima', 'Happy Buddha Purnima', 'Buddhist', 'Pan-India', 'variable', '05-20', $panchang, 'lotus', 'RELIGIOUS'],
    ['ENVIRONMENT_DAY', 'World Environment Day', 'World Environment Day', 'International', 'Global', 'fixed:06-05', null, null, 'leaves', 'AWARENESS'],
    ['ASHURA', 'Muharram / Ashura', 'Muharram / Ashura', 'Islamic', 'Pan-India', 'variable', '06-15', $moon, 'candles', 'REFLECTION'],
    ['FATHERS_DAY', "Father's Day", "Happy Father's Day", 'International', 'India', 'nth:6-0-3', null, 'Third Sunday in June', 'hearts', 'FATHERS_DAY'],
    ['YOGA_DAY', 'International Yoga Day', 'International Yoga Day', 'International', 'India / Global', 'fixed:06-21', null, null, 'sunrise', 'AWARENESS'],
    ['RATH_YATRA', 'Jagannath Rath Yatra', 'Happy Rath Yatra', 'Hindu', 'Odisha / Pan-India', 'variable', '07-05', $panchang, 'bells', 'RELIGIOUS'],
    ['GURU_PURNIMA', 'Guru Purnima', 'Happy Guru Purnima', 'Hindu / Buddhist / Jain', 'Pan-India', 'variable', '07-18', $panchang, 'lotus', 'RELIGIOUS'],
    ['BONALU', 'Bonalu (main observance period)', 'Happy Bonalu', 'Cultural / Hindu', 'Telangana', 'variable', '08-02', $local, 'flowers', 'FESTIVAL_GENERIC'],
    ['VARALAKSHMI_VRATHAM', 'Varalakshmi Vratham', 'Varalakshmi Vratham wishes', 'Hindu', 'South India', 'variable', '08-13', $panchang, 'lotus', 'RELIGIOUS'],
    ['INDEPENDENCE_DAY', 'Independence Day', 'Happy Independence Day', 'National', 'India', 'fixed:08-15', null, null, 'tricolour', 'NATIONAL_DAY'],
    ['MILAD_UN_NABI', 'Milad-un-Nabi / Eid-e-Milad', 'Eid-e-Milad Mubarak', 'Islamic', 'Pan-India', 'variable', '08-15', $moon, 'crescent', 'EID'],
    ['RAKSHA_BANDHAN', 'Raksha Bandhan', 'Happy Raksha Bandhan', 'Hindu / Cultural', 'Pan-India', 'variable', '08-17', $panchang, 'hearts', 'SIBLINGS'],
    ['JANMASHTAMI_SMARTA', 'Krishna Janmashtami (Smarta)', 'Happy Janmashtami', 'Hindu', 'Pan-India', 'variable', '08-24', 'Panchang-based; Vaishnava date may differ', 'bells', 'RELIGIOUS'],
    ['JANMASHTAMI_VAISHNAVA', 'Krishna Janmashtami (Vaishnava)', 'Happy Janmashtami', 'Hindu', 'Pan-India', 'variable', '08-25', 'Panchang-based; tradition-specific', 'bells', 'RELIGIOUS'],
    ['GANESH_CHATURTHI', 'Ganesh Chaturthi / Vinayaka Chavithi', 'Happy Ganesh Chaturthi', 'Hindu', 'Pan-India; major in Maharashtra / Telangana', 'variable', '09-04', $panchang, 'bells', 'RELIGIOUS'],
    ['TEACHERS_DAY', "Teachers' Day", "Happy Teachers' Day", 'National', 'India', 'fixed:09-05', null, null, 'chalk', 'TEACHERS_DAY'],
    ['ONAM', 'Onam / Thiruvonam', 'Happy Onam', 'Cultural / Hindu', 'Kerala / Malayali communities', 'variable', '09-12', 'Regional calendar', 'flowers', 'HARVEST'],
    ['BATHUKAMMA_BEGINS', 'Bathukamma begins (Engili Pula Bathukamma)', 'Happy Bathukamma', 'Cultural / Hindu', 'Telangana', 'variable', '09-30', $local, 'flowers', 'FESTIVAL_GENERIC'],
    ['NAVRATRI_BEGINS', 'Sharad Navratri begins', 'Happy Navratri', 'Hindu', 'Pan-India', 'variable', '09-30', $panchang, 'diyas', 'RELIGIOUS'],
    ['GANDHI_JAYANTI', 'Gandhi Jayanti', 'Remembering Mahatma Gandhi', 'National', 'India', 'fixed:10-02', null, null, 'tricolour', 'REMEMBRANCE'],
    ['SADDULA_BATHUKAMMA', 'Saddula Bathukamma', 'Happy Saddula Bathukamma', 'Cultural / Hindu', 'Telangana', 'variable', '10-07', $local, 'flowers', 'FESTIVAL_GENERIC'],
    ['DURGA_ASHTAMI', 'Durga Ashtami', 'Durga Ashtami wishes', 'Hindu', 'Pan-India', 'variable', '10-07', $panchang, 'bells', 'RELIGIOUS'],
    ['MAHA_NAVAMI', 'Maha Navami / Ayudha Puja', 'Maha Navami wishes', 'Hindu', 'Pan-India / South India', 'variable', '10-08', $panchang, 'flowers', 'RELIGIOUS'],
    ['DUSSEHRA', 'Vijayadashami / Dussehra', 'Happy Dussehra', 'Hindu', 'Pan-India', 'variable', '10-09', $panchang, 'fireworks', 'RELIGIOUS'],
    ['KARWA_CHAUTH', 'Karwa Chauth', 'Happy Karwa Chauth', 'Hindu / Cultural', 'North India', 'variable', '10-18', $panchang, 'diyas', 'FESTIVAL_GENERIC'],
    ['DHANTERAS', 'Dhanteras', 'Happy Dhanteras', 'Hindu', 'Pan-India', 'variable', '10-27', $panchang, 'diyas', 'DIWALI'],
    ['NARAKA_CHATURDASHI', 'Naraka Chaturdashi', 'Happy Naraka Chaturdashi', 'Hindu', 'South India / Pan-India', 'variable', '10-28', $panchang, 'diyas', 'DIWALI'],
    ['DIWALI', 'Diwali / Deepavali', 'Happy Diwali', 'Hindu / Jain / Sikh observance', 'Pan-India', 'variable', '10-29', $panchang, 'diyas', 'DIWALI'],
    ['GOVARDHAN_PUJA', 'Govardhan Puja', 'Happy Govardhan Puja', 'Hindu', 'North India / Pan-India', 'variable', '10-30', $panchang, 'flowers', 'RELIGIOUS'],
    ['BHAI_DOOJ', 'Bhai Dooj', 'Happy Bhai Dooj', 'Hindu / Cultural', 'Pan-India', 'variable', '10-31', $panchang, 'hearts', 'SIBLINGS'],
    ['NAGULA_CHAVITHI', 'Nagula Chavithi', 'Nagula Chavithi wishes', 'Hindu', $ap, 'variable', '11-02', $panchang, 'bells', 'RELIGIOUS'],
    ['CHHATH_PUJA', 'Chhath Puja', 'Happy Chhath Puja', 'Hindu', 'Bihar / Jharkhand / Uttar Pradesh / Pan-India', 'variable', '11-04', $panchang, 'sunrise', 'RELIGIOUS'],
    ['TULASI_VIVAH', 'Tulasi Vivah', 'Tulasi Vivah wishes', 'Hindu', 'Pan-India', 'variable', '11-11', $panchang, 'garland', 'RELIGIOUS'],
    ['KARTHIKA_PURNIMA', 'Karthika Purnima', 'Karthika Purnima wishes', 'Hindu / Sikh / Jain observance', 'Pan-India', 'variable', '11-14', $panchang, 'diyas', 'DIWALI'],
    ['GURU_NANAK_JAYANTI', 'Guru Nanak Jayanti', 'Happy Gurpurab', 'Sikh', 'Pan-India', 'variable', '11-14', $panchang, 'diyas', 'RELIGIOUS'],
    ['SUBRAHMANYA_SHASHTI', 'Subrahmanya Shashti', 'Subrahmanya Shashti wishes', 'Hindu', 'South India', 'variable', '12-03', $panchang, 'bells', 'RELIGIOUS'],
    ['KARTHIGAI_DEEPAM', 'Karthigai Deepam', 'Happy Karthigai Deepam', 'Hindu', 'Tamil Nadu / South India', 'variable', '12-12', 'Regional Panchang-based', 'diyas', 'DIWALI'],
    ['CHRISTMAS', 'Christmas', 'Merry Christmas', 'Christian / National observance', 'Pan-India', 'fixed:12-25', null, null, 'snow', 'CHRISTMAS'],
    ['NEW_YEARS_EVE', "New Year's Eve", "Happy New Year's Eve", 'International', 'Global', 'fixed:12-31', null, null, 'fireworks', 'NEW_YEAR'],
];
$extra = [
    ['NATIONAL_YOUTH_DAY', 'National Youth Day', 'Happy National Youth Day', 'National', 'India', 'fixed:01-12', null, null, 'confetti', 'APPRECIATION'],
    ['NATIONAL_SCIENCE_DAY', 'National Science Day', 'Happy National Science Day', 'National', 'India', 'fixed:02-28', null, null, 'chalk', 'APPRECIATION'],
    ['WOMENS_DAY', "International Women's Day", "Happy Women's Day", 'International', 'Global', 'fixed:03-08', null, null, 'flowers', 'APPRECIATION'],
    ['WORLD_HEALTH_DAY', 'World Health Day', 'World Health Day', 'International', 'Global', 'fixed:04-07', null, null, 'hearts', 'AWARENESS'],
    ['EARTH_DAY', 'Earth Day', 'Happy Earth Day', 'International', 'Global', 'fixed:04-22', null, null, 'leaves', 'AWARENESS'],
    ['NATIONAL_TECHNOLOGY_DAY', 'National Technology Day', 'Happy National Technology Day', 'National', 'India', 'fixed:05-11', null, null, 'chalk', 'APPRECIATION'],
    ['TELANGANA_FORMATION_DAY', 'Telangana Formation Day', 'Happy Telangana Formation Day', 'Regional', 'Telangana', 'fixed:06-02', null, null, 'confetti', 'FESTIVAL_GENERIC'],
    ['DOCTORS_DAY', "National Doctors' Day", "Happy Doctors' Day", 'National', 'India', 'fixed:07-01', null, null, 'hearts', 'APPRECIATION'],
    ['KARGIL_VIJAY_DIWAS', 'Kargil Vijay Diwas', 'Kargil Vijay Diwas', 'National', 'India', 'fixed:07-26', null, null, 'candles', 'REMEMBRANCE'],
    ['FRIENDSHIP_DAY', 'Friendship Day', 'Happy Friendship Day', 'International', 'India', 'nth:8-0-1', null, 'First Sunday in August', 'balloons', 'APPRECIATION'],
    ['NATIONAL_SPORTS_DAY', 'National Sports Day', 'Happy National Sports Day', 'National', 'India', 'fixed:08-29', null, null, 'confetti', 'APPRECIATION'],
    ['ENGINEERS_DAY', "Engineers' Day", "Happy Engineers' Day", 'National', 'India', 'fixed:09-15', null, null, 'chalk', 'APPRECIATION'],
    ['MENTAL_HEALTH_DAY', 'World Mental Health Day', 'World Mental Health Day', 'International', 'Global', 'fixed:10-10', null, null, 'sunrise', 'AWARENESS'],
    ['NATIONAL_UNITY_DAY', 'National Unity Day', 'National Unity Day', 'National', 'India', 'fixed:10-31', null, null, 'tricolour', 'NATIONAL_DAY'],
    ['AP_FORMATION_DAY', 'Andhra Pradesh Formation Day', 'Happy Andhra Pradesh Formation Day', 'Regional', 'Andhra Pradesh', 'fixed:11-01', null, null, 'confetti', 'FESTIVAL_GENERIC'],
    ['CHILDRENS_DAY', "Children's Day", "Happy Children's Day", 'National', 'India', 'fixed:11-14', null, null, 'balloons', 'FESTIVAL_GENERIC'],
    ['MENS_DAY', "International Men's Day", "Happy International Men's Day", 'International', 'Global', 'fixed:11-19', null, null, 'confetti', 'APPRECIATION'],
    ['CONSTITUTION_DAY', 'Constitution Day', 'Constitution Day', 'National', 'India', 'fixed:11-26', null, null, 'tricolour', 'NATIONAL_DAY'],
];
$addFestival = $db->prepare('INSERT IGNORE INTO festivals (code, name, greeting, category, region, date_rule, date_note, theme, template_id) VALUES (?,?,?,?,?,?,?,?,?)');
$addDate = $db->prepare('INSERT IGNORE INTO festival_dates (festival_id, year, festival_date, is_confirmed) SELECT festival_id, 2027, ?, 0 FROM festivals WHERE code = ?');
foreach ([...$workbook, ...$extra] as [$code, $name, $greeting, $category, $region, $rule, $date, $note, $theme, $template]) {
    $addFestival->execute([$code, $name, $greeting, $category, $region, $rule, $note, $theme, $templates[$template]]);
    if ($date !== null) { $addDate->execute(["2027-{$date}", $code]); }
}

// ─── Permissions ───────────────────────────────────────────────────────────
$roleIds = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
$findPerm = $db->prepare('SELECT permission_id FROM permissions WHERE permission_name = ? LIMIT 1');
$addPerm = $db->prepare('INSERT INTO permissions (permission_name, module, action, description) VALUES (?,?,?,?)');
$grant = $db->prepare('INSERT IGNORE INTO role_permissions (role_id, permission_id, scope) VALUES (?,?,?)');
foreach ([
    ['view', 'View festivals and wishes', ['admin', 'hr']],
    ['manage', 'Edit festivals, templates and posters, and prepare wishes', ['admin', 'hr']],
    ['approve', 'Approve wishes for sending and turn automatic wishes on', ['admin']],
] as [$action, $description, $roles]) {
    $findPerm->execute(["wishes.{$action}"]);
    $pid = (int) $findPerm->fetchColumn();
    if (!$pid) {
        $addPerm->execute(["wishes.{$action}", 'wishes', $action, $description]);
        $pid = (int) $db->lastInsertId();
        foreach ($roles as $role) {
            if (isset($roleIds[$role])) { $grant->execute([$roleIds[$role], $pid, 'all']); }
        }
    }
}
echo '  [OK] ' . $db->query('SELECT COUNT(*) FROM festivals')->fetchColumn() . " festivals ready. No wish is sent until an admin approves it.\n";
