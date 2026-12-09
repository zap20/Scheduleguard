import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import '../../core/result.dart';
import '../remote/schedule_api.dart';
import 'app_database.dart';

/// Everything the weekly schedule (By room / By faculty) needs.
class WeeklyScheduleData {
  const WeeklyScheduleData({
    required this.rooms,
    required this.meetings,
    required this.faculty,
    required this.departments,
    required this.attendance,
    this.savedAt,
  });

  final List<Map<String, dynamic>> rooms;
  final List<Map<String, dynamic>> meetings;
  final List<Map<String, dynamic>> faculty;
  final List<Map<String, dynamic>> departments;

  /// This week's attendance color per schedule uid.
  final Map<String, String> attendance;

  /// Set when the data came from the phone's saved copy (offline).
  final DateTime? savedAt;

  bool get fromCache => savedAt != null;
}

/// Keeps the last weekly schedule the phone loaded so the grid opens offline.
class WeeklyScheduleCache {
  WeeklyScheduleCache(this._db);
  final AppDatabase _db;

  static const _key = 'weekly_schedule';
  static const _refreshAfter = Duration(minutes: 10);

  /// Loads from the server and saves a copy; offline, returns the saved copy.
  /// Fails only when the server can't be reached and nothing is saved yet.
  Future<Result<WeeklyScheduleData>> load(ScheduleApi api) async {
    final rooms = await api.listRooms();
    final meetings = await api.listFacultySchedules();
    if (rooms is Success<List<Map<String, dynamic>>> &&
        meetings is Success<List<Map<String, dynamic>>>) {
      final faculty = await api.listFaculty();
      final departments = await api.listDepartments();
      final week = await api.fetchWeekAttendance();
      final saved = await _read();
      final data = WeeklyScheduleData(
        rooms: rooms.data,
        meetings: meetings.data,
        // Keep the saved copy of a list that failed this time.
        faculty: faculty is Success<List<Map<String, dynamic>>>
            ? faculty.data
            : saved?.faculty ?? const [],
        departments: departments is Success<List<Map<String, dynamic>>>
            ? departments.data
            : saved?.departments ?? const [],
        attendance: week is Success<Map<String, String>>
            ? week.data
            : saved?.attendance ?? const {},
      );
      await _write(data);
      return Success(data);
    }
    final saved = await _read();
    if (saved != null) return Success(saved);
    final failure = rooms is Failure<List<Map<String, dynamic>>>
        ? rooms
        : meetings as Failure<List<Map<String, dynamic>>>;
    return Failure(failure.message);
  }

  /// Saves a fresh copy in the background if the saved one is old or missing.
  Future<void> prefetch(ScheduleApi api) async {
    final savedAt = await _savedAt();
    if (savedAt != null &&
        DateTime.now().difference(savedAt) < _refreshAfter) {
      return;
    }
    await load(api);
  }

  Future<DateTime?> _savedAt() async {
    final db = await _db.database;
    final rows = await db.query(
      'json_cache',
      columns: ['cached_at'],
      where: 'cache_key = ?',
      whereArgs: [_key],
    );
    if (rows.isEmpty) return null;
    return DateTime.tryParse(rows.first['cached_at'].toString());
  }

  Future<void> _write(WeeklyScheduleData data) async {
    final db = await _db.database;
    await db.insert(
      'json_cache',
      {
        'cache_key': _key,
        'json': jsonEncode({
          'rooms': data.rooms,
          'meetings': data.meetings,
          'faculty': data.faculty,
          'departments': data.departments,
          'attendance': data.attendance,
          'weekStart': _weekStart(DateTime.now()).toIso8601String(),
        }),
        'cached_at': DateTime.now().toIso8601String(),
      },
      conflictAlgorithm: ConflictAlgorithm.replace,
    );
  }

  Future<WeeklyScheduleData?> _read() async {
    final db = await _db.database;
    final rows = await db.query(
      'json_cache',
      where: 'cache_key = ?',
      whereArgs: [_key],
    );
    if (rows.isEmpty) return null;
    try {
      final map = jsonDecode(rows.first['json'].toString()) as Map;
      final savedAt =
          DateTime.tryParse(rows.first['cached_at'].toString()) ??
              DateTime.now();
      // Attendance colors are per week; drop last week's.
      final sameWeek = map['weekStart']?.toString() ==
          _weekStart(DateTime.now()).toIso8601String();
      final attendance = <String, String>{};
      if (sameWeek && map['attendance'] is Map) {
        (map['attendance'] as Map).forEach((k, v) {
          attendance[k.toString()] = v.toString();
        });
      }
      return WeeklyScheduleData(
        rooms: _list(map['rooms']),
        meetings: _list(map['meetings']),
        faculty: _list(map['faculty']),
        departments: _list(map['departments']),
        attendance: attendance,
        savedAt: savedAt,
      );
    } catch (_) {
      return null;
    }
  }

  static List<Map<String, dynamic>> _list(Object? raw) {
    if (raw is! List) return const [];
    return raw
        .whereType<Map>()
        .map((e) => Map<String, dynamic>.from(e))
        .toList();
  }

  static DateTime _weekStart(DateTime now) {
    final day = DateTime(now.year, now.month, now.day);
    return day.subtract(Duration(days: day.weekday - DateTime.monday));
  }
}
