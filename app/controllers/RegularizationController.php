<?php
/** RegularizationController — late login regularization and early logout requests. */

require_once APPROOT . '/core/AttendancePages.php';

class RegularizationController extends Controller {
    use AttendancePages;

    private $mgmt;
    private int $me;

    public function __construct() {
        $this->requireAuth();
        if (!Roster::ready()) { $this->denyAccess(); }
        $this->mgmt = $this->model('AttendanceManagement');
        $this->me = (int) $_SESSION['user_id'];
    }

    /** Employee page: own late and early days, monthly usage, requests and their status. */
    public function index() {
        $month = $this->monthParam();
        [$from, $to] = [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
        $deductions = [];
        foreach ($this->mgmt->deductions([$this->me], $month) as $d) { $deductions[$d->kind] = $d; }
        $this->viewWithLayout('regularization/index', 'main', [
            'title' => 'Late & Early Requests | Raptor CRM', 'active_tab' => 'regularization', 'month' => $month,
            'days' => $this->mgmt->lateAndEarlyDays($this->me, $from, $to), 'requests' => $this->mgmt->requests([$this->me]),
            'deductions' => $deductions, 'policy' => $this->model('Attendance')->getPolicy(),
        ]);
    }

    public function submit() {
        $this->requirePost('index.php?route=regularization/index');
        $doc = null;
        $upload = $_FILES['supporting_doc']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($upload !== UPLOAD_ERR_NO_FILE) {
            try {
                if ($upload !== UPLOAD_ERR_OK) { throw new RuntimeException('The file is too large or did not finish uploading.'); }
                $doc = Storage::put($_FILES['supporting_doc'], 'regularization');
            } catch (Exception $e) {
                $this->flash('Document upload failed: ' . $e->getMessage());
                $this->redirect('index.php?route=regularization/index');
            }
        }
        $type = (string) ($_POST['type'] ?? '');
        $date = (string) ($_POST['work_date'] ?? '');
        $error = $this->mgmt->submitRequest($this->me, $type, $date, (int) ($_POST['minutes'] ?? 0), (string) ($_POST['reason'] ?? ''), $doc);
        if ($error === null) { $this->audit("Submitted {$type} request for {$date}", 'attendance_requests'); }
        $this->flash($error, 'Request submitted for approval.');
        $this->redirect('index.php?route=regularization/index');
    }

    public function cancel($id = 0) {
        $this->requirePost('index.php?route=regularization/index');
        if ($this->mgmt->requestOwner((int) $id) !== $this->me) { $this->denyAccess(); }
        $error = $this->mgmt->decide((int) $id, 'cancel', false, '', $this->me);
        if ($error === null) { $this->audit("Cancelled attendance request #{$id}", 'attendance_requests', (int) $id); }
        $this->flash($error, 'Request cancelled.');
        $this->redirect('index.php?route=regularization/index');
    }

    /** Managers see their team; HR and Admin see everyone and give the final approval. */
    public function approvals() {
        $this->requireAccess('regularization.approve');
        $scope = AttendanceAccess::scope('regularization.approve');
        $isFinal = $scope === null;
        $all = $this->mgmt->requests($scope);
        $open = $isFinal ? ['pending', 'manager_approved'] : ['pending'];
        $this->viewWithLayout('regularization/approvals', 'main', [
            'title' => 'Regularization | Raptor CRM', 'active_tab' => 'regularization_approvals', 'is_final' => $isFinal, 'me' => $this->me,
            'pending' => array_values(array_filter($all, fn($r) => in_array($r->status, $open, true) && (int) $r->user_id !== $this->me)),
            'history' => array_values(array_filter($all, fn($r) => !in_array($r->status, $open, true) || (int) $r->user_id === $this->me)),
        ]);
    }

    public function decide($id = 0) {
        $this->requirePost('index.php?route=regularization/approvals');
        $this->requireAccess('regularization.approve');
        $id = (int) $id;
        if (!AttendanceAccess::canActOn('regularization.approve', (int) $this->mgmt->requestOwner($id))) { $this->denyAccess(); }
        $action = ($_POST['decision'] ?? '') === 'approve' ? 'approve' : 'reject';
        $error = $this->mgmt->decide($id, $action, AttendanceAccess::coversAll('regularization.approve'), (string) ($_POST['comment'] ?? ''), $this->me);
        if ($error === null) { $this->audit(ucfirst($action) . " attendance request #{$id}", 'attendance_requests', $id); }
        $this->flash($error, $action === 'approve' ? 'Request approved.' : 'Request rejected.');
        $this->redirect('index.php?route=regularization/approvals');
    }
}
