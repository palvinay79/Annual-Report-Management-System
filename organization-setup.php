<?php
/**
 * Organization Profile & Department Configuration
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

require_login();
require_role([ROLE_JDR, ROLE_HOA]);

$user = get_current_user_data();
$db = getDb();

// Update organization profile
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_org') {
    $name = trim($_POST['name'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $tagline = trim($_POST['tagline'] ?? '');
    $website = trim($_POST['website'] ?? '');
    $address = trim($_POST['address'] ?? '');

    $stmt = $db->prepare("
        UPDATE organizations 
        SET name = :name, code = :code, tagline = :tagline, website = :website, address = :address, updated_at = datetime('now')
        WHERE id = 1
    ");
    $stmt->execute([
        ':name' => $name,
        ':code' => $code,
        ':tagline' => $tagline,
        ':website' => $website,
        ':address' => $address
    ]);
    redirect('organization-setup.php?msg=Organization+profile+updated+successfully');
}

// Add new department
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_dept') {
    $deptName = trim($_POST['dept_name'] ?? '');
    $deptCode = trim($_POST['dept_code'] ?? '');
    $email = trim($_POST['contact_email'] ?? '');

    if (!empty($deptName) && !empty($deptCode)) {
        try {
            $stmt = $db->prepare("
                INSERT INTO departments (name, code, contact_email, is_active)
                VALUES (:name, :code, :email, 1)
            ");
            $stmt->execute([
                ':name' => $deptName,
                ':code' => $deptCode,
                ':email' => $email
            ]);
            redirect('organization-setup.php?msg=Department+registered+successfully');
        } catch (Exception $e) {
            $error = "Error adding department: " . $e->getMessage();
        }
    }
}

$org = $db->query("SELECT * FROM organizations WHERE id = 1 LIMIT 1")->fetch();
$departments = $db->query("
    SELECT d.*, u.full_name AS hod_name 
    FROM departments d 
    LEFT JOIN users u ON d.hod_user_id = u.id 
    ORDER BY d.name ASC
")->fetchAll();

$users = $db->query("
    SELECT u.*, d.name AS dept_name 
    FROM users u 
    LEFT JOIN departments d ON u.department_id = d.id 
    ORDER BY u.role ASC
")->fetchAll();

include __DIR__ . '/includes/header.php';
?>

<div class="container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="fw-bold mb-1">Institution & Governance Configuration</h2>
            <p class="text-muted mb-0">Manage university profile, department structure, and academic leadership assignments.</p>
        </div>
    </div>

    <?php if (isset($_GET['msg'])): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i><?= htmlspecialchars($_GET['msg']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Institution Profile Form -->
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-buildings-fill text-primary me-2"></i>Institutional Details
                    </h5>
                </div>
                <div class="card-body p-4">
                    <form action="<?= base_url('organization-setup.php') ?>" method="POST">
                        <input type="hidden" name="action" value="update_org">

                        <div class="row g-3">
                            <div class="col-md-8">
                                <label class="form-label fw-semibold">Institution Name</label>
                                <input type="text" class="form-control" name="name" value="<?= htmlspecialchars($org['name'] ?? '') ?>" required>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label fw-semibold">Code / Acronym</label>
                                <input type="text" class="form-control" name="code" value="<?= htmlspecialchars($org['code'] ?? '') ?>" required>
                            </div>
                            <div class="col-12">
                                <label class="form-label fw-semibold">Motto / Tagline</label>
                                <input type="text" class="form-control" name="tagline" value="<?= htmlspecialchars($org['tagline'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Institutional Website</label>
                                <input type="url" class="form-control" name="website" value="<?= htmlspecialchars($org['website'] ?? '') ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-semibold">Campus Address</label>
                                <input type="text" class="form-control" name="address" value="<?= htmlspecialchars($org['address'] ?? '') ?>">
                            </div>
                        </div>

                        <div class="mt-4 pt-3 border-top text-end">
                            <button type="submit" class="btn btn-primary fw-semibold px-4">
                                <i class="bi bi-check2 me-1"></i> Save Institutional Profile
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Academic Departments -->
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm rounded-3 h-100">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-diagram-3-fill text-primary me-2"></i>Academic Departments
                    </h5>
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#addDeptModal">
                        <i class="bi bi-plus-lg me-1"></i> Add Dept
                    </button>
                </div>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Code</th>
                                <th>Department Name</th>
                                <th>HOD In-Charge</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($departments as $d): ?>
                                <tr>
                                    <td><span class="badge bg-primary font-monospace"><?= htmlspecialchars($d['code']) ?></span></td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= htmlspecialchars($d['name']) ?></div>
                                        <div class="text-muted fs-8"><?= htmlspecialchars($d['contact_email'] ?? '—') ?></div>
                                    </td>
                                    <td><?= htmlspecialchars($d['hod_name'] ?? 'Unassigned') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Institutional Leadership Accounts -->
        <div class="col-12">
            <div class="card border-0 shadow-sm rounded-3">
                <div class="card-header bg-white py-3">
                    <h5 class="fw-bold mb-0 text-dark">
                        <i class="bi bi-people-fill text-primary me-2"></i>Institutional Leadership & Roles Roster
                    </h5>
                </div>
                <div class="table-responsive">
                    <table class="table table-arms align-middle mb-0">
                        <thead>
                            <tr>
                                <th>Role</th>
                                <th>Official Full Name</th>
                                <th>Designation</th>
                                <th>Official Email</th>
                                <th>Department</th>
                                <th>Contact</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($users as $u): ?>
                                <tr>
                                    <td><span class="badge bg-dark"><?= htmlspecialchars($u['role']) ?></span></td>
                                    <td class="fw-bold text-dark"><?= htmlspecialchars($u['full_name']) ?></td>
                                    <td><?= htmlspecialchars($u['designation']) ?></td>
                                    <td><code><?= htmlspecialchars($u['email']) ?></code></td>
                                    <td><?= htmlspecialchars($u['dept_name'] ?? 'Institutional Office') ?></td>
                                    <td class="text-muted fs-8"><?= htmlspecialchars($u['phone'] ?? '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Add Department -->
<div class="modal fade" id="addDeptModal" tabindex="-1">
    <div class="modal-dialog">
        <form action="<?= base_url('organization-setup.php') ?>" method="POST" class="modal-content">
            <input type="hidden" name="action" value="add_dept">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-plus-circle me-2"></i>Register Academic Department</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Code <span class="text-danger">*</span></label>
                    <input type="text" class="form-control font-monospace text-uppercase" name="dept_code" placeholder="e.g. CHE, CIVIL" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Department Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" name="dept_name" placeholder="e.g. Chemical Engineering" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold">Official Contact Email</label>
                    <input type="email" class="form-control" name="contact_email" placeholder="e.g. chemical@iast.ac.in">
                </div>
            </div>
            <div class="modal-footer bg-light">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary fw-semibold"><i class="bi bi-check-lg me-1"></i>Register Department</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
