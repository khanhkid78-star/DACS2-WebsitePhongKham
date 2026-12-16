<?php
class MedicalRecord {
    private $conn;
    private $table_name = "medical_records";

    public function __construct($db) {
        $this->conn = $db;
    }

    public function getAll() {
        return $this->getList(null, null);
    }

    public function getList($doctor_id, $patient_id, $q = '', $from = '', $to = '') {
        $sql = "SELECT m.record_id, m.patient_id, m.doctor_id, m.appointment_id,
                       m.visit_date, m.symptoms, m.diagnosis, m.conclusion,
                       COALESCE(m.patient_name, p.full_name) AS patient_name,
                       COALESCE(m.doctor_name, d.full_name) AS doctor_name,
                       (
                           SELECT string_agg(med.name || ' x' || pd.quantity::text, ', ')
                           FROM prescriptions pr
                           JOIN prescription_details pd ON pd.prescription_id = pr.prescription_id
                           JOIN medicines med ON med.medicine_id = pd.medicine_id
                           WHERE pr.record_id = m.record_id
                       ) AS prescription_text
                FROM " . $this->table_name . " m
                LEFT JOIN patients p ON p.patient_id = m.patient_id
                LEFT JOIN doctors d ON d.doctor_id = m.doctor_id
                WHERE 1 = 1";
        $params = array();
        if ($doctor_id !== null) {
            $sql .= " AND m.doctor_id = :doctor_id";
            $params[':doctor_id'] = $doctor_id;
        }
        if ($patient_id !== null) {
            $sql .= " AND m.patient_id = :patient_id";
            $params[':patient_id'] = $patient_id;
        }

        if ($q !== '') {
            $sql .= " AND (
                COALESCE(m.patient_name, p.full_name, '') ILIKE :q
                OR COALESCE(m.doctor_name, d.full_name, '') ILIKE :q
                OR COALESCE(m.diagnosis, '') ILIKE :q
                OR COALESCE(m.symptoms, '') ILIKE :q
                OR CAST(m.record_id AS TEXT) = :exact
            )";
            $params[':q'] = '%' . $q . '%';
            $params[':exact'] = $q;
        }

        if ($from !== '') {
            $sql .= " AND m.visit_date::date >= :from";
            $params[':from'] = $from;
        }
        if ($to !== '') {
            $sql .= " AND m.visit_date::date <= :to";
            $params[':to'] = $to;
        }


        $sql .= " ORDER BY m.visit_date DESC";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find($record_id, $doctor_id) {
        $sql = "SELECT * FROM " . $this->table_name . " WHERE record_id = :id";
        $params = array(':id' => $record_id);
        if ($doctor_id !== null) {
            $sql .= " AND doctor_id = :doctor_id";
            $params[':doctor_id'] = $doctor_id;
        }
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : null;
    }

    public function getDetail($record_id, $doctor_id = null, $patient_id = null) {
        $sql = "SELECT m.record_id,
                    COALESCE(m.patient_name, p.full_name) AS patient_name,
                    COALESCE(m.doctor_name, d.full_name) AS doctor_name,
                    m.appointment_id,
                    m.visit_date,
                    m.symptoms,
                    m.diagnosis,
                    m.conclusion,
                    m.created_at
                FROM " . $this->table_name . " m
                LEFT JOIN patients p ON p.patient_id = m.patient_id
                LEFT JOIN doctors d ON d.doctor_id = m.doctor_id
                WHERE m.record_id = :id";
        $params = array(':id' => (int) $record_id);
        if ($doctor_id !== null) {
            $sql .= " AND m.doctor_id = :doctor_id";
            $params[':doctor_id'] = (int) $doctor_id;
        }

        if ($patient_id !== null) {
            $sql .= " AND m.patient_id = :patient_id";
            $params[':patient_id'] = (int) $patient_id;
        }
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $medStmt = $this->conn->prepare(
            "SELECT pd.medicine_id,
                    med.name AS medicine_name,
                    med.unit,
                    med.price,
                    pd.quantity,
                    pd.dosage,
                    pd.usage_instructions
            FROM prescriptions pr
            JOIN prescription_details pd ON pd.prescription_id = pr.prescription_id
            JOIN medicines med ON med.medicine_id = pd.medicine_id
            WHERE pr.record_id = :id
            ORDER BY pd.id"
        );
        $medStmt->execute(array(':id' => (int) $record_id));
        $row['medicines'] = $medStmt->fetchAll(PDO::FETCH_ASSOC);
        $svc = $this->conn->prepare("SELECT service_id, service_name, price FROM record_services WHERE record_id = :id ORDER BY service_name");
        $svc->execute(array(':id' => (int) $record_id));
        $row['services'] = $svc->fetchAll(PDO::FETCH_ASSOC);
        return $row;
    }

    public function update($record_id, $symptoms, $diagnosis, $conclusion, $doctor_id) {
        $sql = "UPDATE " . $this->table_name . "
                SET symptoms = :symptoms, diagnosis = :diagnosis, conclusion = :conclusion
                WHERE record_id = :id";
        $params = array(
            ':symptoms' => $symptoms,
            ':diagnosis' => $diagnosis,
            ':conclusion' => $conclusion,
            ':id' => $record_id,
        );
        if ($doctor_id !== null) {
            $sql .= " AND doctor_id = :doctor_id";
            $params[':doctor_id'] = $doctor_id;
        }
        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function updateWithPrescription($record_id, $symptoms, $diagnosis, $conclusion, $doctor_id, $lines, $serviceIds = array()) {
        $this->conn->beginTransaction();
        try {
            $sql = "UPDATE " . $this->table_name . "
                    SET symptoms = :symptoms, diagnosis = :diagnosis, conclusion = :conclusion
                    WHERE record_id = :id";
            $params = array(
                ':symptoms' => $symptoms,
                ':diagnosis' => $diagnosis,
                ':conclusion' => $conclusion,
                ':id' => $record_id,
            );
            if ($doctor_id !== null) {
                $sql .= " AND doctor_id = :doctor_id";
                $params[':doctor_id'] = $doctor_id;
            }
            $stmt = $this->conn->prepare($sql);
            $stmt->execute($params);

            $checkSql = "SELECT 1 FROM " . $this->table_name . " WHERE record_id = :id";
            $checkParams = array(':id' => $record_id);
            if ($doctor_id !== null) {
                $checkSql .= " AND doctor_id = :doctor_id";
                $checkParams[':doctor_id'] = $doctor_id;
            }
            $check = $this->conn->prepare($checkSql);
            $check->execute($checkParams);
            if (!$check->fetchColumn()) {
                $this->conn->rollBack();
                return false;
            }

            $this->conn->prepare(
                "DELETE FROM prescription_details
                WHERE prescription_id IN (SELECT prescription_id FROM prescriptions WHERE record_id = :id)"
            )->execute(array(':id' => $record_id));
            $this->conn->prepare("DELETE FROM prescriptions WHERE record_id = :id")->execute(array(':id' => $record_id));

            if (!empty($lines)) {
                $prescription = $this->conn->prepare(
                    "INSERT INTO prescriptions (record_id) VALUES (CAST(:record_id AS integer))"
                );
                $prescription->execute(array(':record_id' => $record_id));
                $prescription_id = (int) $this->conn->lastInsertId('prescriptions_prescription_id_seq');
                $detail = $this->conn->prepare(
                    "INSERT INTO prescription_details
                        (prescription_id, medicine_id, quantity, dosage, usage_instructions)
                    VALUES
                        (CAST(:prescription_id AS integer), CAST(:medicine_id AS integer), CAST(:quantity AS integer), :dosage, :usage)"
                );
                foreach ($lines as $line) {
                    $detail->execute(array(
                        ':prescription_id' => $prescription_id,
                        ':medicine_id' => $line['medicine_id'],
                        ':quantity' => $line['quantity'],
                        ':dosage' => $line['dosage'],
                        ':usage' => $line['usage'],
                    ));
                }
            }

            $owner = $this->conn->prepare("SELECT doctor_id FROM medical_records WHERE record_id = :id");
            $owner->execute(array(':id' => $record_id));
            $this->saveServices($record_id, (int) $owner->fetchColumn(), $serviceIds);

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            return false;
        }
    }

    private function saveServices($recordId, $doctorId, $serviceIds) {
        $bill = $this->conn->prepare("SELECT 1 FROM invoices WHERE record_id = :id");
        $bill->execute(array(':id' => $recordId));
        if ($bill->fetchColumn()) {
            return false;
        }
        $this->conn->prepare("DELETE FROM record_services WHERE record_id = :id")->execute(array(':id' => $recordId));
        $insert = $this->conn->prepare(
            "INSERT INTO record_services (record_id, service_id, service_name, price)
            SELECT CAST(:record_id AS integer), s.service_id, s.name, s.price
            FROM services s
            JOIN specialties sp ON sp.specialty_id = s.specialty_id
            JOIN doctors d ON d.doctor_id = CAST(:doctor_id AS integer)
                AND lower(btrim(d.specialty)) = lower(btrim(sp.name))
            WHERE s.service_id = CAST(:service_id AS integer)"
        );
        foreach ($serviceIds as $serviceId) {
            $insert->execute(array(
                ':record_id' => $recordId,
                ':doctor_id' => (int) $doctorId,
                ':service_id' => (int) $serviceId,
            ));
        }
        return true;
    }

    public function createWithPrescription($data, $lines, $serviceIds = array()) {
        $check = $this->conn->prepare(
            "SELECT record_id FROM " . $this->table_name . " WHERE appointment_id = :id"
        );
        $check->execute(array(':id' => $data['appointment_id']));
        if ($check->fetch(PDO::FETCH_ASSOC)) {
            return false;
        }

        $this->conn->beginTransaction();
        try {
            $stmt = $this->conn->prepare(
                "INSERT INTO " . $this->table_name . "
                    (patient_id, patient_name, doctor_id, doctor_name, appointment_id,
                     visit_date, symptoms, diagnosis, conclusion)
                 VALUES
                    (:patient_id, :patient_name, :doctor_id, :doctor_name, :appointment_id,
                     :visit_date, :symptoms, :diagnosis, :conclusion)
                 RETURNING record_id"
            );
            $stmt->execute(array(
                ':patient_id' => $data['patient_id'],
                ':patient_name' => $data['patient_name'],
                ':doctor_id' => $data['doctor_id'],
                ':doctor_name' => $data['doctor_name'],
                ':appointment_id' => $data['appointment_id'],
                ':visit_date' => $data['visit_date'],
                ':symptoms' => $data['symptoms'],
                ':diagnosis' => $data['diagnosis'],
                ':conclusion' => $data['conclusion'],
            ));
            $record_id = (int) $stmt->fetchColumn();

            if (!empty($lines)) {
                $prescription = $this->conn->prepare(
                    "INSERT INTO prescriptions (record_id) VALUES (CAST(:record_id AS integer))"
                );
                $prescription->execute(array(':record_id' => $record_id));
                $prescription_id = (int) $this->conn->lastInsertId('prescriptions_prescription_id_seq');
                $detail = $this->conn->prepare(
                    "INSERT INTO prescription_details
                        (prescription_id, medicine_id, quantity, dosage, usage_instructions)
                    VALUES
                        (CAST(:prescription_id AS integer), CAST(:medicine_id AS integer), CAST(:quantity AS integer), :dosage, :usage)"
                );
                foreach ($lines as $line) {
                    $detail->execute(array(
                        ':prescription_id' => $prescription_id,
                        ':medicine_id' => $line['medicine_id'],
                        ':quantity' => $line['quantity'],
                        ':dosage' => $line['dosage'],
                        ':usage' => $line['usage'],
                    ));
                }
            }

            $done = $this->conn->prepare(
                "UPDATE appointments SET status = 'Completed' WHERE appointment_id = :id"
            );
            $done->execute(array(':id' => $data['appointment_id']));
            $this->saveServices($record_id, $data['doctor_id'], $serviceIds);
            $this->conn->commit();
            return $record_id;
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            throw $e;
        }
    }


    public function historyFor($column, $id) {
        if (!in_array($column, array('patient_id', 'doctor_id'), true)) {
            return array();
        }
        $sql = "SELECT m.visit_date,
                       m.symptoms,
                       m.diagnosis,
                       m.conclusion,
                       m.created_at,
                       COALESCE(m.patient_name, p.full_name) AS patient_name,
                        COALESCE(m.doctor_name, d.full_name) AS doctor_name,
                       (
                           SELECT json_agg(json_build_object(
                               'service_name', rs.service_name,
                               'price', rs.price
                           ) ORDER BY rs.service_name)
                           FROM record_services rs WHERE rs.record_id = m.record_id
                       ) AS services,
                       (
                           SELECT json_agg(json_build_object(
                               'medicine_name', med.name,
                               'unit', med.unit,
                               'quantity', pd.quantity,
                               'dosage', pd.dosage,
                               'usage_instructions', pd.usage_instructions,
                               'price', med.price
                           ) ORDER BY pd.id)
                           FROM prescriptions pr
                           JOIN prescription_details pd ON pd.prescription_id = pr.prescription_id
                           JOIN medicines med ON med.medicine_id = pd.medicine_id
                           WHERE pr.record_id = m.record_id
                       ) AS medicines
                FROM medical_records m
                LEFT JOIN patients p ON p.patient_id = m.patient_id
                LEFT JOIN doctors d ON d.doctor_id = m.doctor_id
                WHERE m." . $column . " = :id
                ORDER BY m.visit_date DESC";
        $stmt = $this->conn->prepare($sql);
        $stmt->execute(array(':id' => (int) $id));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $i => $row) {
            $rows[$i]['medicines'] = !empty($row['medicines']) ? json_decode($row['medicines'], true) : array();
            $rows[$i]['services'] = !empty($row['services']) ? json_decode($row['services'], true) : array();
        }
        return $rows;
    }

    public function findIdByAppointment($appointment_id) {
        $stmt = $this->conn->prepare(
            "SELECT record_id FROM medical_records WHERE appointment_id = :id ORDER BY record_id DESC LIMIT 1"
        );
        $stmt->execute(array(':id' => (int) $appointment_id));
        return (int) $stmt->fetchColumn();
    }
}