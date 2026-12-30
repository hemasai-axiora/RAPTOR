<?php
/**
 * Migration 0119 — Seed company job roles into recruitment_job_descriptions.
 * Only inserts missing role titles so existing templates are preserved.
 */

if (!isset($db)) {
    require_once dirname(__DIR__) . '/app/config/config.php';
    require_once dirname(__DIR__) . '/app/core/Database.php';
    $db = Database::getInstance()->getConnection();
}

$roles = [
    ['Associate Software Engineer', 'IT Team', 'Develop, test, and maintain web applications and backend APIs under senior engineering guidance.', "- Write clean, well-tested PHP/JS code\n- Assist in debugging and production issue resolution\n- Collaborate with team leads on sprint deliverables", 'PHP, MySQL, HTML/CSS, JavaScript, Git', 0.5],
    ['Graduate Trainee Engineer', 'IT Team', 'Entry-level engineering trainee working across software development, testing, and support tasks.', "- Learn core codebase architecture and coding standards\n- Complete assigned module tasks and unit tests\n- Participate in code reviews and daily standups", 'Core PHP, SQL, JavaScript, Problem Solving', 0.0],
    ['Software Engineer', 'IT Team', 'Design, build, and optimize scalable features across Raptor CRM, HRMS, and client platforms.', "- Architect and deliver full-stack modules\n- Write automated tests and maintain high code quality\n- Collaborate with product and QA teams", 'PHP 8+, MySQL, REST APIs, JavaScript, Git', 2.0],
    ['Software Engineer – II', 'IT Team', 'Mid-senior software engineer owning core system modules, performance tuning, and mentoring junior engineers.', "- Lead feature architecture and database schema design\n- Conduct code reviews and enforce security best practices\n- Optimize application latency and reliability", 'PHP 8+, MySQL, Docker, AWS, System Design', 3.0],
    ['Principal Software Engineer / Lead Engineer', 'IT Team', 'Technical lead responsible for platform architecture, engineering standards, and cross-team delivery.', "- Define technical roadmap and system architecture\n- Mentor engineering teams and review critical PRs\n- Drive reliability, security, and CI/CD excellence", 'PHP, Distributed Systems, AWS, Docker, Leadership', 6.0],
    ['System Administrator', 'IT Operations', 'Manage cloud infrastructure, Linux servers, Docker containers, backups, and security compliance.', "- Maintain AWS EC2, RDS/MySQL, and S3 backups\n- Monitor server health, SSL, and access controls\n- Automate deployments and incident response", 'Linux, Docker, AWS, Nginx/Apache, Bash', 2.0],
    ['Content Creator', 'Digital Marketing', 'Create engaging written, visual, and video content for digital campaigns, social media, and brand growth.', "- Produce social media posts, reels, and campaign copy\n- Collaborate with marketing on product launches\n- Track engagement metrics and refine messaging", 'Copywriting, Canva/Design, Social Media, Storytelling', 1.0],
    ['Digital Marketing Executive', 'Digital Marketing', 'Plan and execute SEO, email campaigns, paid ads, and lead generation funnels.', "- Manage email broadcasts and deliverability health\n- Run social/search campaigns and track ROI\n- Optimize landing pages and conversion rates", 'SEO, Email Marketing, Meta/Google Ads, Analytics', 1.5],
    ['Sales Executive', 'Sales', 'Drive outbound outreach, product demos, and customer acquisition for Axiora solutions.', "- Qualify inbound and outbound leads in CRM\n- Conduct product demos and follow-ups\n- Achieve monthly sales and pipeline targets", 'B2B Sales, CRM, Communication, Negotiation', 1.0],
    ['Senior Sales Executive', 'Sales', 'Own enterprise deal cycles, strategic client relationships, and revenue targets.', "- Manage end-to-end enterprise sales pipeline\n- Mentor junior sales executives and refine pitches\n- Close high-value contracts and renewals", 'Enterprise Sales, Pipeline Management, Negotiation', 3.0],
    ['HR Talent Acquisition', 'Hiring Team', 'Source, screen, and coordinate interviews for technical and non-technical roles across teams.', "- Manage job postings and candidate pipelines\n- Conduct initial HR screenings and schedule interviews\n- Coordinate offers and onboarding handoffs", 'Sourcing, Screening, ATS, Communication', 1.0],
    ['HR Recruiter Talent Acquisition', 'Hiring Team', 'Execute end-to-end recruitment drives, campus/lateral hiring, and candidate engagement.', "- Source candidates via job portals and referrals\n- Coordinate technical assessments and interview panels\n- Maintain accurate ATS stage tracking", 'Recruitment, Interview Coordination, Sourcing', 1.5],
    ['Sr HR Talent Acquisition', 'Hiring Team', 'Lead strategic hiring initiatives, employer branding, and stakeholder alignment across departments.', "- Partner with department heads on workforce planning\n- Optimize hiring velocity and offer acceptance rates\n- Mentor recruitment specialists", 'Talent Strategy, Stakeholder Management, Negotiation', 3.5],
    ['HR Team Lead', 'Hiring Team', 'Oversee HR operations, talent acquisition team performance, attendance/leave governance, and employee engagement.', "- Lead the HR and Talent Acquisition team\n- Ensure policy compliance, payroll readiness, and appraisals\n- Drive retention and culture initiatives", 'HR Operations, Leadership, Compliance, ATS', 4.0],
    ['Manager Operations and Trainings', 'Operations', 'Oversee daily operations, employee training programs, and cross-functional process execution.', "- Manage operational workflows and team KPIs\n- Design and deliver onboarding and upskilling programs\n- Coordinate between leadership and delivery teams", 'Operations Management, Training, Leadership', 4.0],
    ['Intern', 'Internship', 'Hands-on internship program supporting engineering, marketing, HR, or operations teams.', "- Assist team members with real-world project tasks\n- Learn industry tools, workflows, and best practices\n- Present weekly progress and learnings", 'Eagerness to Learn, Communication, Basic Domain Skills', 0.0],
];

$adminId = (int) ($db->query("SELECT u.user_id FROM users u JOIN roles r ON u.role_id = r.role_id WHERE LOWER(r.role_name) = 'admin' ORDER BY u.user_id ASC LIMIT 1")->fetchColumn() ?: 1);
$exists = $db->prepare('SELECT template_id FROM recruitment_job_descriptions WHERE LOWER(title) = LOWER(?) LIMIT 1');
$insert = $db->prepare('INSERT INTO recruitment_job_descriptions (title, department, job_summary, responsibilities, required_skills, min_experience_years, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)');

$added = 0;
foreach ($roles as [$title, $dept, $summary, $resp, $skills, $exp]) {
    $exists->execute([$title]);
    if (!$exists->fetchColumn()) {
        $insert->execute([$title, $dept, $summary, $resp, $skills, $exp, $adminId]);
        $added++;
    }
}

echo "  [OK] Seeded {$added} company role template(s) into recruitment_job_descriptions.\n";
