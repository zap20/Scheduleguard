-- ScheduleGuard schema
-- MySQL 8+ / MariaDB 10.4+
--
-- User side (normalized):
--   user            account identity + auth + role
--   departmentUser  user ↔ department membership (one department per user)
--   faculty         Faculty-only profile (employmentType)
--   student         Student-only profile (yearLevel, studentType, enrollment eval)
--   userProfile     read-only view joining the four

CREATE DATABASE IF NOT EXISTS scheduleguard
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE scheduleguard;

SET FOREIGN_KEY_CHECKS = 0;

DROP VIEW IF EXISTS userProfile;
DROP TABLE IF EXISTS auditLog;
DROP TABLE IF EXISTS enrollment;
DROP TABLE IF EXISTS block;
DROP TABLE IF EXISTS attendanceRecord;
DROP TABLE IF EXISTS schedule;
DROP TABLE IF EXISTS classBlockMember;
DROP TABLE IF EXISTS classBlock;
DROP TABLE IF EXISTS subject;
DROP TABLE IF EXISTS curriculum;
DROP TABLE IF EXISTS student;
DROP TABLE IF EXISTS faculty;
DROP TABLE IF EXISTS departmentUser;
DROP TABLE IF EXISTS `user`;
DROP TABLE IF EXISTS room;
DROP TABLE IF EXISTS department;

SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE department (
  uid VARCHAR(36) NOT NULL,
  name VARCHAR(150) NOT NULL,
  status ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_department_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE room (
  uid VARCHAR(36) NOT NULL,
  name VARCHAR(100) NOT NULL,
  building VARCHAR(100) NOT NULL,
  capacity INT UNSIGNED NOT NULL,
  roomType ENUM('LAB', 'LECTURE') NOT NULL DEFAULT 'LECTURE',
  allowOverlap TINYINT(1) NOT NULL DEFAULT 0,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_room_building_name (building, name),
  KEY idx_room_type (roomType)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Account identity + auth. Role-specific data lives in faculty / student.
-- Department membership lives in departmentUser (one department per user).
CREATE TABLE `user` (
  uid VARCHAR(36) NOT NULL,
  firstName VARCHAR(100) NOT NULL,
  lastName VARCHAR(100) NOT NULL,
  email VARCHAR(191) NOT NULL,
  schoolId VARCHAR(20) NOT NULL,
  role ENUM('Checker', 'Faculty', 'Dean', 'HR', 'ProgramHead', 'Student') NOT NULL,
  phoneNumber VARCHAR(30) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Active',
  -- Auth fields (required for bcrypt + token-based API access; not part of domain model)
  passwordHash VARCHAR(255) NOT NULL,
  apiToken CHAR(64) NULL,
  tokenExpiresAt DATETIME NULL,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_user_email (email),
  UNIQUE KEY uq_user_api_token (apiToken),
  UNIQUE KEY uq_user_school_role (schoolId, role),
  KEY idx_user_role (role),
  KEY idx_user_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- User ↔ department (currently 1:1; separate from account so department is not a user column).
CREATE TABLE departmentUser (
  userId VARCHAR(36) NOT NULL,
  departmentId VARCHAR(36) NOT NULL,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (userId),
  KEY idx_department_user_department (departmentId),
  CONSTRAINT fk_department_user_user
    FOREIGN KEY (userId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT fk_department_user_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE faculty (
  userId VARCHAR(36) NOT NULL,
  employmentType ENUM('Regular', 'PartTime') NOT NULL DEFAULT 'Regular',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (userId),
  KEY idx_faculty_employment (employmentType),
  CONSTRAINT fk_faculty_user
    FOREIGN KEY (userId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE student (
  userId VARCHAR(36) NOT NULL,
  yearLevel ENUM('1st Year', '2nd Year', '3rd Year', '4th Year') NOT NULL,
  studentType ENUM('Regular', 'Irregular') NOT NULL DEFAULT 'Regular',
  -- Program Head must Approve before student can be assigned to a class block.
  enrollmentEvalStatus ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
  enrollmentEvalBy VARCHAR(36) NULL,
  enrollmentEvalAt DATETIME NULL,
  enrollmentEvalTerm VARCHAR(20) NULL,
  enrollmentEvalNotes VARCHAR(500) NULL,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (userId),
  KEY idx_student_year (yearLevel),
  KEY idx_student_type (studentType),
  KEY idx_student_eval (enrollmentEvalStatus),
  KEY idx_student_eval_by (enrollmentEvalBy),
  CONSTRAINT fk_student_user
    FOREIGN KEY (userId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT fk_student_eval_by
    FOREIGN KEY (enrollmentEvalBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Read model: account + department + role profiles (not updatable).
CREATE VIEW userProfile AS
SELECT
  u.uid,
  du.departmentId,
  u.firstName,
  u.lastName,
  u.email,
  u.schoolId,
  u.role,
  u.phoneNumber,
  u.status,
  f.employmentType,
  s.yearLevel,
  s.studentType,
  s.enrollmentEvalStatus,
  s.enrollmentEvalBy,
  s.enrollmentEvalAt,
  s.enrollmentEvalNotes,
  u.passwordHash,
  u.apiToken,
  u.tokenExpiresAt,
  u.createdAt
FROM `user` u
LEFT JOIN departmentUser du ON du.userId = u.uid
LEFT JOIN faculty f ON f.userId = u.uid
LEFT JOIN student s ON s.userId = u.uid;

CREATE TABLE curriculum (
  uid VARCHAR(36) NOT NULL,
  departmentId VARCHAR(36) NOT NULL,
  majorName VARCHAR(100) NOT NULL,
  curriculumYear SMALLINT UNSIGNED NOT NULL,
  isActive TINYINT(1) NOT NULL DEFAULT 0,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_curriculum_dept_major_year (departmentId, majorName, curriculumYear),
  KEY idx_curriculum_department (departmentId),
  KEY idx_curriculum_active (departmentId, majorName, isActive),
  CONSTRAINT fk_curriculum_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE subject (
  uid VARCHAR(36) NOT NULL,
  departmentId VARCHAR(36) NOT NULL,
  servingDepartmentId VARCHAR(36) NULL,
  code VARCHAR(50) NOT NULL,
  title VARCHAR(200) NOT NULL,
  yearLevel ENUM('1st Year', '2nd Year', '3rd Year', '4th Year') NOT NULL,
  semester ENUM('1st Semester', '2nd Semester', 'Summer') NOT NULL,
  curriculumYear SMALLINT UNSIGNED NOT NULL,
  curriculumId VARCHAR(36) NULL,
  subjectType ENUM('MAJOR', 'MINOR') NOT NULL DEFAULT 'MAJOR',
  units DECIMAL(4,1) NOT NULL DEFAULT 3.0,
  lectureHours DECIMAL(4,2) NOT NULL DEFAULT 0,
  labHours DECIMAL(4,2) NOT NULL DEFAULT 0,
  labSessionCount TINYINT UNSIGNED NOT NULL DEFAULT 1,
  preferredRoomType ENUM('LAB', 'LECTURE') NOT NULL DEFAULT 'LECTURE',
  gymOnly TINYINT(1) NOT NULL DEFAULT 0,
  campusOnly TINYINT(1) NOT NULL DEFAULT 0,
  requiresRoom TINYINT(1) NOT NULL DEFAULT 1,
  timeWindowStart TIME NULL,
  timeWindowEnd TIME NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Active',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_subject_curriculum_code (curriculumId, code),
  KEY idx_subject_department (departmentId),
  KEY idx_subject_curriculum (curriculumId),
  KEY idx_subject_serving_department (servingDepartmentId),
  KEY idx_subject_type (subjectType),
  KEY idx_subject_year_sem (yearLevel, semester),
  KEY idx_subject_curriculum_year (curriculumYear),
  KEY idx_subject_status (status),
  CONSTRAINT fk_subject_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_subject_curriculum
    FOREIGN KEY (curriculumId) REFERENCES curriculum (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_subject_serving_department
    FOREIGN KEY (servingDepartmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE schedule (
  uid VARCHAR(36) NOT NULL,
  facultyId VARCHAR(36) NULL,
  roomId VARCHAR(36) NULL,
  departmentId VARCHAR(36) NOT NULL,
  createdBy VARCHAR(36) NOT NULL,
  subjectId VARCHAR(36) NOT NULL,
  day VARCHAR(20) NOT NULL,
  startTime TIME NOT NULL,
  endTime TIME NOT NULL,
  academicYear SMALLINT UNSIGNED NOT NULL,
  semester VARCHAR(10) NOT NULL,
  yearLevel ENUM('1st Year', '2nd Year', '3rd Year', '4th Year') NULL,
  blockNumber INT UNSIGNED NULL,
  blockName VARCHAR(100) NULL,
  classBlockId VARCHAR(36) NULL,
  studentType VARCHAR(20) NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'draft',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  KEY idx_schedule_faculty (facultyId),
  KEY idx_schedule_room (roomId),
  KEY idx_schedule_department (departmentId),
  KEY idx_schedule_created_by (createdBy),
  KEY idx_schedule_subject (subjectId),
  KEY idx_schedule_term (academicYear, semester),
  KEY idx_schedule_block (departmentId, yearLevel, academicYear, semester, blockNumber),
  KEY idx_schedule_class_block (classBlockId),
  CONSTRAINT fk_schedule_faculty
    FOREIGN KEY (facultyId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_room
    FOREIGN KEY (roomId) REFERENCES room (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_created_by
    FOREIGN KEY (createdBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_schedule_subject
    FOREIGN KEY (subjectId) REFERENCES subject (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Class section blocks (Dean creates; Program Head assigns students).
-- Distinct from `block`, which is a student hold/clearance record.
CREATE TABLE classBlock (
  uid VARCHAR(36) NOT NULL,
  departmentId VARCHAR(36) NOT NULL,
  yearLevel ENUM('1st Year', '2nd Year', '3rd Year', '4th Year') NOT NULL,
  blockNumber INT UNSIGNED NOT NULL,
  name VARCHAR(100) NOT NULL,
  academicYear SMALLINT UNSIGNED NOT NULL,
  semester VARCHAR(10) NOT NULL,
  studentType VARCHAR(20) NULL,
  createdBy VARCHAR(36) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Open',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_class_block_slot (departmentId, yearLevel, academicYear, semester, blockNumber),
  KEY idx_class_block_department (departmentId),
  KEY idx_class_block_term (academicYear, semester),
  KEY idx_class_block_created_by (createdBy),
  CONSTRAINT fk_class_block_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_class_block_created_by
    FOREIGN KEY (createdBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE classBlockMember (
  uid VARCHAR(36) NOT NULL,
  classBlockId VARCHAR(36) NOT NULL,
  studentId VARCHAR(36) NOT NULL,
  assignedBy VARCHAR(36) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'assigned',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_class_block_member (classBlockId, studentId),
  KEY idx_class_block_member_student (studentId),
  KEY idx_class_block_member_assigned_by (assignedBy),
  CONSTRAINT fk_class_block_member_block
    FOREIGN KEY (classBlockId) REFERENCES classBlock (uid)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT fk_class_block_member_student
    FOREIGN KEY (studentId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_class_block_member_assigned_by
    FOREIGN KEY (assignedBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE schedule
  ADD CONSTRAINT fk_schedule_class_block
  FOREIGN KEY (classBlockId) REFERENCES classBlock (uid)
  ON UPDATE CASCADE
  ON DELETE SET NULL;

CREATE TABLE attendanceRecord (
  uid VARCHAR(36) NOT NULL,
  scheduleId VARCHAR(36) NOT NULL,
  checkerId VARCHAR(36) NOT NULL,
  status ENUM('Present', 'Late', 'WrongRoom', 'NoSchedule', 'Absent', 'EarlyOut', 'NotVisited', 'Excused') NOT NULL,
  -- NotVisited = the checker did not visit this class (0 counted minutes; blocks auto-absent).
  -- In = arrival scan, Out = leaving scan. An Out scan more than 15 minutes
  -- before class end is EarlyOut (minutes from scan to end are counted).
  scanType ENUM('In', 'Out') NOT NULL DEFAULT 'In',
  -- 1 when the checker's phone had no connection when the record was saved.
  isOffline TINYINT(1) NOT NULL DEFAULT 0,
  -- 1 = Absent created by the server: the faculty member was scanned in a later
  -- class that day and this earlier, ended class had no scan. A real scan replaces it.
  isAutoAbsent TINYINT(1) NOT NULL DEFAULT 0,
  timestamp DATETIME NOT NULL,
  syncedAt DATETIME NULL,
  -- Checker mobile sync idempotency (nullable for web/seed rows).
  clientLocalId VARCHAR(36) NULL,
  deviceMeta VARCHAR(500) NULL,
  -- Checker's reason, required for NotVisited (why the class was not visited).
  remarks VARCHAR(255) NULL,
  -- How an Absent / Not visited mark was sent: Single (one class from the weekly
  -- schedule) or Bulk (missed classes marked together). NULL for scans and auto rows.
  markMode ENUM('Single', 'Bulk') NULL,
  -- Same id on every row of one bulk mark, so HR can review them together.
  markBatchId VARCHAR(36) NULL,
  -- HR review of Not visited: Approved stays Not visited (not counted), Declined becomes Absent.
  reviewStatus ENUM('Pending', 'Approved', 'Declined') NULL,
  reviewedBy VARCHAR(36) NULL,
  reviewedAt DATETIME NULL,
  reviewNote VARCHAR(255) NULL,
  -- HR edits (e.g. Absent → Excused). originalStatus is the status before the first change;
  -- every change is also in attendanceEdit.
  originalStatus VARCHAR(20) NULL,
  editedBy VARCHAR(36) NULL,
  editedAt DATETIME NULL,
  editReason VARCHAR(255) NULL,
  -- Countable late/absent hours use schedule.startTime/endTime + ATTENDANCE_GRACE_MINUTES
  -- (default 20). Scan within grace → 0 late. Scan after grace → late from class start
  -- (e.g. 07:35 → 35 min). Absent/NoSchedule → full class duration.
  PRIMARY KEY (uid),
  UNIQUE KEY uq_attendance_client_local_id (clientLocalId),
  KEY idx_attendance_schedule (scheduleId),
  KEY idx_attendance_checker (checkerId),
  KEY idx_attendance_schedule_scan (scheduleId, scanType, timestamp),
  KEY idx_attendance_mark_batch (markBatchId),
  KEY idx_attendance_review (reviewStatus),
  CONSTRAINT fk_attendance_schedule
    FOREIGN KEY (scheduleId) REFERENCES schedule (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_attendance_checker
    FOREIGN KEY (checkerId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- HR changes to attendance records (edits, Not visited approvals and declines).
CREATE TABLE attendanceEdit (
  uid VARCHAR(36) NOT NULL,
  attendanceId VARCHAR(36) NOT NULL,
  action ENUM('Edit', 'Approve', 'Decline') NOT NULL,
  oldStatus VARCHAR(20) NOT NULL,
  newStatus VARCHAR(20) NOT NULL,
  reason VARCHAR(255) NULL,
  editedBy VARCHAR(36) NOT NULL,
  editedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  KEY idx_attendance_edit_record (attendanceId),
  CONSTRAINT fk_attendance_edit_record
    FOREIGN KEY (attendanceId) REFERENCES attendanceRecord (uid)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_attendance_edit_user
    FOREIGN KEY (editedBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Faculty leave added by HR. Absences and Not visited marks on these days count as On leave.
CREATE TABLE facultyLeave (
  uid VARCHAR(36) NOT NULL,
  facultyId VARCHAR(36) NOT NULL,
  dateFrom DATE NOT NULL,
  dateTo DATE NOT NULL,
  leaveType ENUM('Sick', 'Vacation', 'OfficialBusiness', 'Emergency', 'Other') NOT NULL,
  note VARCHAR(255) NULL,
  createdBy VARCHAR(36) NOT NULL,
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  KEY idx_faculty_leave_dates (facultyId, dateFrom, dateTo),
  CONSTRAINT fk_faculty_leave_faculty
    FOREIGN KEY (facultyId) REFERENCES `user` (uid)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_faculty_leave_creator
    FOREIGN KEY (createdBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE block (
  uid VARCHAR(36) NOT NULL,
  studentId VARCHAR(36) NOT NULL,
  departmentId VARCHAR(36) NOT NULL,
  issuedBy VARCHAR(36) NOT NULL,
  reason TEXT NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'Active',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  KEY idx_block_student (studentId),
  KEY idx_block_department (departmentId),
  KEY idx_block_issued_by (issuedBy),
  CONSTRAINT fk_block_student
    FOREIGN KEY (studentId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_block_department
    FOREIGN KEY (departmentId) REFERENCES department (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_block_issued_by
    FOREIGN KEY (issuedBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE enrollment (
  uid VARCHAR(36) NOT NULL,
  studentId VARCHAR(36) NOT NULL,
  scheduleId VARCHAR(36) NOT NULL,
  assignedBy VARCHAR(36) NOT NULL,
  status VARCHAR(30) NOT NULL DEFAULT 'assigned',
  createdAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  UNIQUE KEY uq_enrollment_student_schedule (studentId, scheduleId),
  KEY idx_enrollment_schedule (scheduleId),
  KEY idx_enrollment_assigned_by (assignedBy),
  CONSTRAINT fk_enrollment_student
    FOREIGN KEY (studentId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_enrollment_schedule
    FOREIGN KEY (scheduleId) REFERENCES schedule (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT,
  CONSTRAINT fk_enrollment_assigned_by
    FOREIGN KEY (assignedBy) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE systemSetting (
  settingKey VARCHAR(64) NOT NULL,
  settingValue TEXT NOT NULL,
  updatedAt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (settingKey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auditLog (
  uid VARCHAR(36) NOT NULL,
  userId VARCHAR(36) NOT NULL,
  relatedRecordId VARCHAR(36) NULL,
  action VARCHAR(50) NOT NULL,
  module VARCHAR(50) NOT NULL,
  message TEXT NOT NULL,
  timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (uid),
  KEY idx_audit_user (userId),
  KEY idx_audit_module (module),
  KEY idx_audit_related (relatedRecordId),
  CONSTRAINT fk_audit_user
    FOREIGN KEY (userId) REFERENCES `user` (uid)
    ON UPDATE CASCADE
    ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
