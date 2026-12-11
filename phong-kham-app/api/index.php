<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/style.css' || $path === '/public/css/style.css') {
    header('Content-Type: text/css; charset=UTF-8');
    readfile(__DIR__ . '/../public/css/style.css');
    exit;
}

if ($path === '/site.js' || $path === '/public/js/site.js') {
    header('Content-Type: application/javascript; charset=UTF-8');
    readfile(__DIR__ . '/../public/js/site.js');
    exit;
}

if ($path === '/photos/lobby.jpg' || $path === '/public/photos/lobby.jpg') {
    header('Content-Type: image/jpeg');
    readfile(__DIR__ . '/../public/photos/lobby.jpg');
    exit;
}

if ($path === '/photos/qr-bank.jpg' || $path === '/public/photos/qr-bank.jpg') {
    header('Content-Type: image/jpeg');
    readfile(__DIR__ . '/../public/photos/qr-bank.jpg');
    exit;
}

require_once __DIR__ . '/../app/helpers/Auth.php';
require_once __DIR__ . '/../app/controllers/AuthController.php';
require_once __DIR__ . '/../app/controllers/BookingController.php';
require_once __DIR__ . '/../app/controllers/RecordController.php';
require_once __DIR__ . '/../app/controllers/InvoiceController.php';
require_once __DIR__ . '/../app/controllers/MedicineController.php';
require_once __DIR__ . '/../app/controllers/AdminController.php';
require_once __DIR__ . '/../app/controllers/PersonController.php';
require_once __DIR__ . '/../app/controllers/ServiceController.php';

Auth::startSession();

try {
    $sweepDb = (new Database())->getConnection();
    if ($sweepDb) {
        $sweepMails = (new Appointment($sweepDb))->sweep();
        if ($sweepMails) {
            register_shutdown_function(function () use ($sweepDb, $sweepMails) {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                require_once __DIR__ . '/../app/helpers/Notify.php';
                foreach ($sweepMails as $mail) {
                    Notify::mailPatient($sweepDb, $mail['patient_id'], $mail['subject'], $mail['letter']);
                }
            });
        }
    }
} catch (Exception $e) {
}

$action = isset($_GET['action']) ? $_GET['action'] : 'home';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['posted_user_id'])) {
    $postedUser = (int) $_POST['posted_user_id'];
    $currentUser = (int) ($_SESSION['user_id'] ?? 0);
    if ($postedUser !== $currentUser) {
        Auth::flash('Tài khoản trên trình duyệt vừa đổi. Hãy tải lại rồi thao tác lại.');
        header('Location: /index.php');
        exit();
    }
}

switch ($action) {

    case 'login':
        (new AuthController())->showLogin();
        break;
    case 'do_login':
        (new AuthController())->login();
        break;
    case 'logout':
        (new AuthController())->logout();
        break;

    case 'register':
        (new AuthController())->showRegister();
        break;
    case 'do_register':
        (new AuthController())->register();
        break;

    case 'booking':
        (new BookingController())->showForm();
        break;
    case 'submit_booking':
        (new BookingController())->submit();
        break;
    case 'my_appointments':
        (new BookingController())->myAppointments();
        break;

    case 'receptionist_appointments':
        (new BookingController())->manageAppointments();
        break;
    case 'update_appointment_status':
        (new BookingController())->updateStatus();
        break;
    case 'invoices':
        (new InvoiceController())->listInvoices();
        break;

    case 'doctor_records':
        (new RecordController())->listRecords();
        break;

    case 'nurse_medicines':
        (new MedicineController())->listMedicines();
        break;

    case 'admin_users':
        (new AdminController())->listUsers();
        break;

    case 'doctor_photo':
        require_once __DIR__ . '/../app/config/database.php';
        require_once __DIR__ . '/../app/models/Person.php';
        $photo = (new Person((new Database())->getConnection()))->readPhoto('doctor', (int) ($_GET['id'] ?? 0));
        if (!$photo) {
            http_response_code(404);
            exit();
        }
        header('Content-Type: ' . $photo['mime']);
        header('Cache-Control: public, max-age=3600');
        echo $photo['bytes'];
        exit();

    case 'home':

    case 'about':
        require_once __DIR__ . '/../app/config/database.php';
        $db = (new Database())->getConnection();
        $doctors = $db->query(
            "SELECT doctor_id, full_name, specialty, degree, gender,
                    (photo IS NOT NULL AND photo <> '') AS has_photo
             FROM doctors
             ORDER BY specialty, full_name"
        )->fetchAll(PDO::FETCH_ASSOC);
        require __DIR__ . '/../app/views/home.php';
        break;

        case 'cancel_appointment':
        (new BookingController())->cancel();
        break;
    case 'save_record':
        (new RecordController())->save();
        break;
    case 'update_record':
        (new RecordController())->update();
        break;
    case 'save_medicine':
        (new MedicineController())->save();
        break;
    case 'delete_medicine':
        (new MedicineController())->delete();
        break;
    case 'create_invoice':
        (new InvoiceController())->create();
        break;
    case 'invoice_preview':
        (new InvoiceController())->preview();
        break;
    case 'invoice_detail':
        (new InvoiceController())->detail();
        break;
    case 'pay_invoice':
        (new InvoiceController())->pay();
        break;
    case 'submit_proof':
        (new InvoiceController())->submitProof();
        break;
    case 'invoice_proof':
        (new InvoiceController())->proof();
        break;
    case 'save_user':
        (new AdminController())->saveUser();
        break;
    case 'delete_user':
        (new AdminController())->deleteUser();
        break;

    case 'account':
        (new AuthController())->showAccount();
        break;
    case 'save_account':
        (new AuthController())->saveAccount();
        break;
    case 'save_profile':
        (new AuthController())->saveProfile();
        break;
    case 'account_photo':
        (new AuthController())->accountPhoto();
        break;
    case 'delete_account':
        (new AuthController())->deleteOwnAccount();
        break;

    case 'appointment_rows':
        (new BookingController())->appointmentRows();
        break;
    case 'update_appointment':
        (new BookingController())->updateAppointment();
        break;
    case 'record_rows':
        (new RecordController())->rows();
        break;
    case 'record_detail':
        (new RecordController())->detail();
        break;

        case 'staff_history':
        (new RecordController())->history();
        break;
    case 'appointment_record':
        (new RecordController())->byAppointment();
        break;


    case 'medicine_rows':
        (new MedicineController())->rows();
        break;
    case 'admin_stats':
        (new AdminController())->showStats();
        break;
    case 'admin_stats_data':
        (new AdminController())->statsData();
        break;

    case 'staff':
        (new PersonController())->show();
        break;
    case 'staff_rows':
        (new PersonController())->rows();
        break;
    case 'staff_detail':
        (new PersonController())->detail();
        break;
    case 'staff_photo':
        (new PersonController())->photo();
        break;
    case 'staff_save':
        (new PersonController())->save();
        break;
    case 'staff_delete':
        (new PersonController())->remove();
        break;
    
    case 'services':
        (new ServiceController())->show();
        break;
    case 'save_service':
        (new ServiceController())->save();
        break;
    case 'delete_service':
        (new ServiceController())->delete();
        break;
    case 'service_options':
        (new ServiceController())->options();
        break;

    case 'notifications':
        (new AuthController())->notifications();
        break;
    case 'notifications_read':
        (new AuthController())->readNotifications();
        break;

    case 'whoami':
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array(
            'user_id' => (int) ($_SESSION['user_id'] ?? 0),
            'role' => (string) ($_SESSION['role'] ?? ''),
        ));
        exit();

    default:
        header('Location: /index.php?action=home');
        exit();
}