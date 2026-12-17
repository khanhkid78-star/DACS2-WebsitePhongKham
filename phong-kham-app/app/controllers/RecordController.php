<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/MedicalRecord.php';
require_once __DIR__ . '/../models/Appointment.php';
require_once __DIR__ . '/../models/Medicine.php';
require_once __DIR__ . '/../helpers/Auth.php';

class RecordController {
    private function bag() {
        $db = (new Database())->getConnection();
        return array(
            'records' => new MedicalRecord($db),
            'appointments' => new Appointment($db),
            'medicines' => new Medicine($db),
        );
    }

    public function listRecords() {
        Auth::checkRole(array('doctor', 'admin'));
        $bag = $this->bag();
        $role = Auth::getRole();
        $doctorId = (int) ($_SESSION['doctor_id'] ?? 0);

        if ($role === 'doctor' && $doctorId < 1) {
            $records = array();
            $openAppointments = array();
        } else {
            $filter = ($role === 'doctor') ? $doctorId : null;
            $records = $bag['records']->getList($filter, null);
            $openAppointments = $bag['appointments']->getOpenForRecord($filter);
        }

        $doctors = array();
        if ($role === 'admin') {
            $doctors = (new Database())->getConnection()->query("SELECT doctor_id, full_name FROM doctors ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);
        }

        $medicines = $bag['medicines']->getAll();
        $editRecord = null;
        $editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        if ($editId > 0) {
            $editRecord = $bag['records']->find($editId, ($role === 'doctor') ? $doctorId : null);
        }

        require_once __DIR__ . '/../views/doctor/medical_records.php';
    }

    public function save() {
        Auth::checkRole(array('doctor', 'admin'));
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /index.php?action=doctor_records');
            exit();
        }

        $role = Auth::getRole();
        $doctorId = (int) ($_SESSION['doctor_id'] ?? 0);
        if ($role === 'doctor' && $doctorId < 1) {
            Auth::flash('Tài khoản bác sĩ chưa gắn hồ sơ bác sĩ.');
            header('Location: /index.php?action=doctor_records');
            exit();
        }

        $appointmentId = (int) ($_POST['appointment_id'] ?? 0);
        $symptoms = trim($_POST['symptoms'] ?? '');
        $diagnosis = trim($_POST['diagnosis'] ?? '');
        $conclusion = trim($_POST['conclusion'] ?? '');

        if ($appointmentId < 1 || $symptoms === '' || $diagnosis === '' || $conclusion === '') {
            Auth::flash('Chọn lịch và điền triệu chứng, chẩn đoán, kết luận.');
            header('Location: /index.php?action=doctor_records');
            exit();
        }

        $bag = $this->bag();
        $filter = ($role === 'doctor') ? $doctorId : null;
        $appointment = $bag['appointments']->findScheduled($appointmentId, $filter);

        if (!$appointment) {
            Auth::flash('Lịch chưa duyệt, không thuộc bạn, hoặc đã quá 2 giờ.');
            header('Location: /index.php?action=doctor_records');
            exit();
        }

        $clean = array();
        foreach ($this->readLines() as $line) {
            $touched = $line['medicine_id'] || $line['quantity'] || $line['dosage'] !== '' || $line['usage'] !== '';
            if (!$touched) {
                continue;
            }
            if ($line['medicine_id'] < 1 || $line['quantity'] < 1) {
                Auth::flash('Mỗi dòng thuốc cần chọn thuốc và số lượng.');
                header('Location: /index.php?action=doctor_records');
                exit();
            }
            $clean[] = $line;
        }

        $pendingMail = null;
        try {
            $recordId = $bag['records']->createWithPrescription(array(
                'patient_id' => (int) $appointment['patient_id'],
                'patient_name' => $appointment['patient_name'],
                'doctor_id' => (int) $appointment['doctor_id'],
                'doctor_name' => $appointment['doctor_name'],
                'appointment_id' => (int) $appointment['appointment_id'],
                'visit_date' => $appointment['appointment_date'],
                'symptoms' => $symptoms,
                'diagnosis' => $diagnosis,
                'conclusion' => $conclusion,
            ), $clean, isset($_POST['service_id']) ? $_POST['service_id'] : array());

            if ($recordId) {
                require_once __DIR__ . '/../helpers/Notify.php';
                $db = (new Database())->getConnection();
                $when = date('H:i d/m/Y', strtotime($appointment['appointment_date']));
                Notify::send(
                    $db,
                    'patient',
                    (int) $appointment['patient_id'],
                    'Đã có kết quả khám',
                    'BS. ' . $appointment['doctor_name'] . ' đã ghi bệnh án buổi ' . $when . '. Chẩn đoán: ' . $diagnosis . '. Xem mục Bệnh án sau khi đăng nhập.',
                    '/index.php?action=my_appointments#ho-so'
                );


                try {
                    $payStmt = $db->prepare("SELECT payment_method FROM appointments WHERE appointment_id = :id");
                    $payStmt->execute(array(':id' => (int) $appointment['appointment_id']));
                    $method = (string) $payStmt->fetchColumn();
                    if (!in_array($method, array('Tiền mặt', 'Chuyển khoản', 'Thẻ'), true)) {
                        $method = 'Tiền mặt';
                    }
                    require_once __DIR__ . '/../models/Invoice.php';
                    (new Invoice($db))->createFromRecord($recordId, $method);
                    $inv = $db->prepare("SELECT invoice_id, total_amount, payment_method FROM invoices WHERE record_id = :id ORDER BY invoice_id DESC LIMIT 1");
                    $inv->execute(array(':id' => $recordId));
                    $bill = $inv->fetch(PDO::FETCH_ASSOC);
                    if ($bill) {
                        Notify::send(
                            $db,
                            'patient',
                            (int) $appointment['patient_id'],
                            'Có hóa đơn cần thanh toán',
                            'Hóa đơn #' . (int) $bill['invoice_id'] . ' tổng ' . number_format((float) $bill['total_amount'], 0, ',', '.') . ' đ, thanh toán bằng ' . $bill['payment_method'] . '.',
                            '/index.php?action=my_appointments#hoa-don'
                        );
                    }
                } catch (Exception $e) {
                }


                Notify::send(
                    $db,
                    'receptionists',
                    0,
                    'Bệnh nhân đã khám xong',
                    $appointment['patient_name'] . ' đã khám xong với BS. ' . $appointment['doctor_name'] . ' (lịch #' . (int) $appointment['appointment_id'] . '). Hóa đơn đã được tạo.',
                    '/index.php?action=invoices'
                );

                $rx = '';
                if ($clean) {
                    $names = $db->prepare("SELECT medicine_id, name, unit FROM medicines WHERE medicine_id = :id");
                    foreach ($clean as $line) {
                        $names->execute(array(':id' => $line['medicine_id']));
                        $med = $names->fetch(PDO::FETCH_ASSOC);
                        $rx .= '- ' . ($med['name'] ?? 'Thuốc') . ' (' . ($med['unit'] ?? '') . '): ' . $line['quantity'] . ', liều ' . $line['dosage'] . '. ' . $line['usage'] . "\n";
                    }
                } else {
                    $rx = "- Chưa kê đơn thuốc.\n";
                }
                $letter = "Kính gửi " . $appointment['patient_name'] . ",\n\n"
                    . "Phòng Khám Đa Khoa Hưng Định đã lưu hồ sơ buổi khám của quý khách.\n\n"
                    . "Mã hồ sơ: #" . $recordId . "\n"
                    . "Mã lịch: #" . (int) $appointment['appointment_id'] . "\n"
                    . "Bác sĩ: " . $appointment['doctor_name'] . "\n"
                    . "Thời gian khám: " . $when . "\n"
                    . "Triệu chứng: " . $symptoms . "\n"
                    . "Chẩn đoán: " . $diagnosis . "\n"
                    . "Kết luận: " . $conclusion . "\n\n"
                    . "Đơn thuốc:\n" . $rx . "\n"
                    . "Lịch này đã chuyển sang trạng thái Đã khám xong. Quý khách đăng nhập để xem bệnh án và hóa đơn khi lễ tân lập.\n"
                    . "Dùng thuốc đúng liều. Nếu triệu chứng nặng hơn, gọi 0931 999 309.\n\n"
                    . "Trân trọng,\nPhòng Khám Đa Khoa Hưng Định\n128 Nguyễn Văn Trỗi, Phú Nhuận, TP. Hồ Chí Minh";

                    if (!empty($bill)) {
                        $letter .= "\nHóa đơn #" . (int) $bill['invoice_id'] . "\n";
                        $letter .= "Tổng: " . number_format((float) $bill['total_amount'], 0, ',', '.') . " đ\n";
                        $letter .= "Hình thức: " . $bill['payment_method'] . "\n";
                        $letter .= "Trạng thái: Chưa thanh toán\n";
                    }

                    $pendingMail = array(
                        'db' => $db,
                        'patient_id' => (int) $appointment['patient_id'],
                        'subject' => 'Kết quả khám #' . $recordId . ' - Phòng Khám Hưng Định',
                        'letter' => $letter,
                    );
                    Auth::flash('Đã lưu bệnh án. Lịch chuyển sang đã khám xong.', true);

            } else {
                Auth::flash('Lịch này đã có bệnh án.');
            }
        } catch (Throwable $e) {
            Auth::flash('Không lưu được bệnh án: ' . $e->getMessage());
        }
        $target = '/index.php?action=doctor_records';
        $tab = Auth::currentTab();
        if ($tab !== '') {
            $target .= '&tab=' . urlencode($tab);
        }

        if ($pendingMail) {
            Notify::mailPatient(
                $pendingMail['db'],
                $pendingMail['patient_id'],
                $pendingMail['subject'],
                $pendingMail['letter']
            );
        }
        
        header('Location: ' . $target);
        exit();
    }

    public function update() {
        Auth::checkRole(array('doctor', 'admin'));
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: /index.php?action=doctor_records');
            exit();
        }
        $id = (int) ($_POST['record_id'] ?? 0);
        $symptoms = trim($_POST['symptoms'] ?? '');
        $diagnosis = trim($_POST['diagnosis'] ?? '');
        $conclusion = trim($_POST['conclusion'] ?? '');
        if ($id < 1 || $symptoms === '' || $diagnosis === '' || $conclusion === '') {
            Auth::flash('Điền đủ triệu chứng, chẩn đoán và kết luận.');
            header('Location: /index.php?action=doctor_records');
            exit();
        }

        $clean = array();
        foreach ($this->readLines() as $line) {
            $touched = $line['medicine_id'] || $line['quantity'] || $line['dosage'] !== '' || $line['usage'] !== '';
            if (!$touched) {
                continue;
            }
            if ($line['medicine_id'] < 1 || $line['quantity'] < 1) {
                Auth::flash('Mỗi dòng thuốc cần chọn thuốc và số lượng.');
                header('Location: /index.php?action=doctor_records');
                exit();
            }
            $clean[] = $line;
        }

        $doctorFilter = null;
        if (Auth::getRole() === 'doctor') {
            $doctorFilter = (int) ($_SESSION['doctor_id'] ?? 0);
            if ($doctorFilter < 1) {
                Auth::flash('Tài khoản bác sĩ chưa gắn hồ sơ.');
                header('Location: /index.php?action=doctor_records');
                exit();
            }
        }

        $bill = (new Database())->getConnection()->prepare("SELECT 1 FROM invoices WHERE record_id = :id");
        $bill->execute(array(':id' => $id));
        $hasInvoice = (bool) $bill->fetchColumn();
        $picked = isset($_POST['service_id']) ? $_POST['service_id'] : array();
        
        if ($this->bag()['records']->updateWithPrescription($id, $symptoms, $diagnosis, $conclusion, $doctorFilter, $clean, $picked)) {
            Auth::flash($hasInvoice ? 'Đã cập nhật bệnh án. Dịch vụ giữ nguyên vì đã có hóa đơn.' : 'Đã cập nhật bệnh án.', true);
        } else {
            Auth::flash('Không sửa được bệnh án này.');
        }
        header('Location: /index.php?action=doctor_records');
        exit();
    }


    public function rows() {
        Auth::checkRole(array('doctor', 'admin'));
        $bag = $this->bag();
        $role = Auth::getRole();
        $doctorId = (int) ($_SESSION['doctor_id'] ?? 0);
        $filter = ($role === 'doctor') ? $doctorId : null;
        $picked = (int) ($_GET['doctor_id'] ?? 0);
        if ($role === 'admin' && $picked > 0) {
            $filter = $picked;
        }
        $records = ($role === 'doctor' && $doctorId < 1)
            ? array()
            : $bag['records']->getList($filter, null, trim($_GET['q'] ?? ''), trim($_GET['from'] ?? ''), trim($_GET['to'] ?? ''));
        require __DIR__ . '/../views/doctor/_record_rows.php';
        exit();
    }

    public function detail() {
        Auth::checkRole(array('doctor', 'admin', 'patient'));
        header('Content-Type: application/json; charset=UTF-8');

        $id = (int) ($_GET['id'] ?? 0);
        if ($id < 1) {
            echo json_encode(array('ok' => false, 'error' => 'Thiếu mã hồ sơ'));
            exit();
        }

        $role = Auth::getRole();
        $doctorFilter = null;
        if ($role === 'doctor') {
            $doctorFilter = (int) ($_SESSION['doctor_id'] ?? 0);
            if ($doctorFilter < 1) {
                echo json_encode(array('ok' => false, 'error' => 'Tài khoản bác sĩ chưa gắn hồ sơ'));
                exit();
            }
        }
        $patientFilter = null;
        if ($role === 'patient') {
            $patientFilter = (int) ($_SESSION['patient_id'] ?? 0);
            if ($patientFilter < 1) {
                echo json_encode(array('ok' => false, 'error' => 'Tài khoản chưa gắn hồ sơ bệnh nhân'));
                exit();
            }
        }

        $detail = $this->bag()['records']->getDetail($id, $doctorFilter, $patientFilter);
        if (!$detail) {
            echo json_encode(array('ok' => false, 'error' => 'Không tìm thấy hồ sơ'));
            exit();
        }

        echo json_encode(array('ok' => true, 'data' => $detail), JSON_UNESCAPED_UNICODE);
        exit();
    }

    public function history() {
        $kind = $_GET['kind'] ?? '';
        if ($kind === 'patient') {
            Auth::checkRole(array('admin', 'receptionist'));
            $column = 'patient_id';
        } elseif ($kind === 'doctor') {
            Auth::checkRole(array('admin'));
            $column = 'doctor_id';
        } else {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(array('ok' => false, 'error' => 'Không có lịch sử cho mục này'));
            exit();
        }
        $id = (int) ($_GET['id'] ?? 0);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array(
            'ok' => true,
            'items' => $id > 0 ? $this->bag()['records']->historyFor($column, $id) : array(),
        ), JSON_UNESCAPED_UNICODE);
        exit();
    }

    public function byAppointment() {
        Auth::checkRole(array('admin', 'receptionist', 'patient', 'doctor'));
        header('Content-Type: application/json; charset=UTF-8');
        $appointmentId = (int) ($_GET['appointment_id'] ?? 0);
        $db = (new Database())->getConnection();
        $appt = $db->prepare("SELECT patient_id, doctor_id FROM appointments WHERE appointment_id = :id");
        $appt->execute(array(':id' => $appointmentId));
        $row = $appt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            echo json_encode(array('ok' => false, 'error' => 'Không thấy lịch hẹn'));
            exit();
        }
        $role = Auth::getRole();
        $doctorFilter = null;
        $patientFilter = null;
        if ($role === 'patient' && (int) $row['patient_id'] !== (int) ($_SESSION['patient_id'] ?? 0)) {
            echo json_encode(array('ok' => false, 'error' => 'Không xem được lịch của người khác'));
            exit();
        }
        if ($role === 'doctor' && (int) $row['doctor_id'] !== (int) ($_SESSION['doctor_id'] ?? 0)) {
            echo json_encode(array('ok' => false, 'error' => 'Không xem được lịch của bác sĩ khác'));
            exit();
        }
        if ($role === 'patient') {
            $patientFilter = (int) $row['patient_id'];
        }
        if ($role === 'doctor') {
            $doctorFilter = (int) $row['doctor_id'];
        }
        $recordId = $this->bag()['records']->findIdByAppointment($appointmentId);
        if ($recordId < 1) {
            echo json_encode(array('ok' => false, 'error' => 'Lịch này chưa có bệnh án'));
            exit();
        }
        $detail = $this->bag()['records']->getDetail($recordId, $doctorFilter, $patientFilter);
        echo json_encode(array('ok' => (bool) $detail, 'data' => $detail), JSON_UNESCAPED_UNICODE);
        exit();
    }

    private function readLines() {
        $ids = isset($_POST['medicine_id']) ? (array) $_POST['medicine_id'] : array();
        $qtys = isset($_POST['quantity']) ? (array) $_POST['quantity'] : array();
        $dosages = isset($_POST['dosage']) ? (array) $_POST['dosage'] : array();
        $usages = isset($_POST['usage']) ? (array) $_POST['usage'] : array();
        $lines = array();
        $total = count($ids);
        for ($i = 0; $i < $total; $i++) {
            $lines[] = array(
                'medicine_id' => (int) (isset($ids[$i]) ? $ids[$i] : 0),
                'quantity' => (int) (isset($qtys[$i]) ? $qtys[$i] : 0),
                'dosage' => trim(isset($dosages[$i]) ? $dosages[$i] : ''),
                'usage' => trim(isset($usages[$i]) ? $usages[$i] : ''),
            );
        }
        return $lines;
    }
}