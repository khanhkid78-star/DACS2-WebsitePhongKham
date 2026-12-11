<?php
require_once __DIR__ . '/../../helpers/Auth.php';
Auth::startSession();
if (!Auth::isLoggedIn()) {
    header('Location: /index.php?action=login');
    exit();
}
require_once __DIR__ . '/../partials/header.php';
require_once __DIR__ . '/../partials/navbar.php';

$dob = '';
if (!empty($profile['date_of_birth'])) {
    $dob = substr((string) $profile['date_of_birth'], 0, 10);
}
$genders = array('Nam', 'Nữ', 'Khác');
$currentGender = (string) ($profile['gender'] ?? '');
if ($currentGender !== '' && !in_array($currentGender, $genders, true)) {
    array_unshift($genders, $currentGender);
}
?>

<h2>Tài khoản</h2>
<p class="lead">Vai trò: <?php echo htmlspecialchars(Auth::roleLabel($accountUser['role'])); ?>. Bạn không đổi được quyền.</p>

<?php if ($accountKind !== 'admin' && $profile): ?>
<form class="card profile-sheet" action="/index.php?action=save_profile" method="POST" enctype="multipart/form-data">
    <aside class="profile-side">
        <div class="shot">
            <img id="profile-preview" class="avatar avatar-lg<?php echo empty($profile['photo']) ? ' is-hidden' : ''; ?>" alt=""
                <?php if (!empty($profile['photo'])): ?>src="/index.php?action=account_photo"<?php endif; ?>>
            <span id="profile-fallback" class="avatar avatar-lg avatar-empty<?php echo !empty($profile['photo']) ? ' is-hidden' : ''; ?>">
                <?php echo htmlspecialchars(mb_substr((string) ($profile['full_name'] ?? '?'), 0, 1)); ?>
            </span>
            <button class="shot-x" id="profile-clear" type="button" aria-label="Xóa ảnh" <?php echo empty($profile['photo']) ? 'hidden' : ''; ?>>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
            </button>
        </div>
        <label>Ảnh đại diện
            <input type="file" id="profile-photo" name="photo" accept="image/jpeg,image/png,image/webp">
        </label>
        <input type="hidden" name="clear_photo" id="clear-photo" value="">
    </aside>

    <div class="profile-main">
        <label>Họ tên <input type="text" name="full_name" required value="<?php echo htmlspecialchars((string) ($profile['full_name'] ?? '')); ?>"></label>
        <div class="form-row">
            <label>Ngày sinh <input type="date" name="date_of_birth" required max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($dob); ?>"></label>
            <label>Giới tính
                <select name="gender" required>
                    <?php foreach ($genders as $g): ?>
                        <option value="<?php echo htmlspecialchars($g); ?>" <?php echo $currentGender === $g ? 'selected' : ''; ?>><?php echo htmlspecialchars($g); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        </div>
        <div class="form-row">
            <label>Số điện thoại <input type="tel" name="phone" required pattern="\d{10}" maxlength="10" value="<?php echo htmlspecialchars((string) ($profile['phone'] ?? '')); ?>"></label>
            <label>Email <input type="email" name="email" required value="<?php echo htmlspecialchars((string) ($profile['email'] ?? '')); ?>"></label>
        </div>
        <?php if ($accountKind === 'patient'): ?>
            <label>Địa chỉ <input type="text" name="address" required value="<?php echo htmlspecialchars((string) ($profile['address'] ?? '')); ?>"></label>
            <div class="form-row">
                <label>CCCD <input type="text" name="cccd" required inputmode="numeric" pattern="\d{12}" maxlength="12" value="<?php echo htmlspecialchars((string) ($profile['cccd'] ?? '')); ?>"></label>
                <label>Số BHYT <input type="text" name="bhyt" required inputmode="numeric" pattern="\d{10,15}" maxlength="15" value="<?php echo htmlspecialchars((string) ($profile['bhyt'] ?? '')); ?>"></label>
            </div>
        <?php elseif ($accountKind === 'doctor' || $accountKind === 'nurse'): ?>
            <div class="form-row">
                <label>Chuyên khoa <input type="text" name="specialty" required value="<?php echo htmlspecialchars((string) ($profile['specialty'] ?? '')); ?>"></label>
                <label>Bằng cấp <input type="text" name="degree" required value="<?php echo htmlspecialchars((string) ($profile['degree'] ?? '')); ?>"></label>
            </div>
        <?php else: ?>
            <label>Địa chỉ <input type="text" name="address" required value="<?php echo htmlspecialchars((string) ($profile['address'] ?? '')); ?>"></label>
            <label>Ca làm <input type="text" name="shift" required value="<?php echo htmlspecialchars((string) ($profile['shift'] ?? '')); ?>"></label>
        <?php endif; ?>
        <p><button class="btn-navy" type="submit">Lưu hồ sơ</button></p>
    </div>
</form>
<?php endif; ?>

<div class="card form-wide account-card">
    <form id="account-save" action="/index.php?action=save_account" method="POST">
    <div class="form-row">
        <label>Tên đăng nhập
            <input type="text" name="username" required value="<?php echo htmlspecialchars((string) $accountUser['username']); ?>">
        </label>
        <label>Mật khẩu mới
            <input type="password" name="password" minlength="5" placeholder="Để trống nếu không đổi">
        </label>
    </div>
</form>
<div class="account-actions">
    <button class="btn-navy" type="submit" form="account-save">Lưu tài khoản</button>
    <form action="/index.php?action=delete_account" method="POST" onsubmit="return confirm('Xóa tài khoản này? Hồ sơ khám bệnh vẫn được giữ.');">
        <button class="btn-logout" type="submit">Xóa tài khoản</button>
    </form>
</div>
</div>

<?php require_once __DIR__ . '/../partials/footer.php'; ?>