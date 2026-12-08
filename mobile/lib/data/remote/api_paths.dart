class ApiPaths {
  ApiPaths._();

  static const login = '/auth/login.php';
  static const logout = '/auth/logout.php';
  static const me = '/auth/me.php';

  static const attendanceSync = '/attendance/sync.php';
  static const attendanceAnalytics = '/attendance/analytics.php';
  static const attendanceOversight = '/attendance/oversight.php';
  static const attendanceReview = '/attendance/review.php';
  static const attendanceMine = '/attendance/mine.php';
  static const attendanceWeek = '/attendance/week.php';

  static const roomsIndex = '/rooms/index.php';
  static const schedulesFacultyView = '/schedules/faculty-view.php';
  static const schedulesStudentView = '/schedules/student-view.php';
  static const studentSchedule = '/student/schedule.php';
  static const facultyIndex = '/faculty/index.php';
  static const departmentsIndex = '/departments/index.php';
}
