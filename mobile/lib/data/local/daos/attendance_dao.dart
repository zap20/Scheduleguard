import 'package:sqflite/sqflite.dart';

import '../../../core/constants.dart';
import '../../models/attendance_record.dart';
import '../app_database.dart';

/// Writes + sync-state for local `attendance_record` only.
class AttendanceDao {
  AttendanceDao(this._db);
  final AppDatabase _db;

  /// Insert a new capture. Always forces [sync_status] = pending.
  Future<void> insertAttendance(AttendanceRecord record) async {
    final db = await _db.database;
    final row = Map<String, dynamic>.from(record.toMap())
      ..['sync_status'] = AppConstants.syncPending
      ..['sync_error'] = null;
    await db.insert(
      'attendance_record',
      row,
      conflictAlgorithm: ConflictAlgorithm.abort,
    );
  }

  Future<List<AttendanceRecord>> getPendingAttendance() async {
    final db = await _db.database;
    final rows = await db.query(
      'attendance_record',
      where: 'sync_status = ? OR sync_status = ?',
      whereArgs: [AppConstants.syncPending, AppConstants.syncFailed],
      orderBy: 'recorded_at ASC',
    );
    return rows.map(AttendanceRecord.fromMap).toList();
  }

  Future<void> markSynced(String localId, String serverId) async {
    final db = await _db.database;
    await db.update(
      'attendance_record',
      {
        'server_id': serverId,
        'sync_status': AppConstants.syncSynced,
        'sync_error': null,
      },
      where: 'local_id = ?',
      whereArgs: [localId],
    );
  }

  Future<void> markFailed(String localId, String error) async {
    final db = await _db.database;
    await db.update(
      'attendance_record',
      {
        'sync_status': AppConstants.syncFailed,
        'sync_error': error,
      },
      where: 'local_id = ?',
      whereArgs: [localId],
    );
  }

  Future<void> markSyncing(String localId) async {
    final db = await _db.database;
    await db.update(
      'attendance_record',
      {
        'sync_status': AppConstants.syncSyncing,
        'sync_error': null,
      },
      where: 'local_id = ?',
      whereArgs: [localId],
    );
  }

  Future<List<AttendanceRecord>> listRecent({int limit = 40}) async {
    final db = await _db.database;
    final rows = await db.query(
      'attendance_record',
      orderBy: 'recorded_at DESC',
      limit: limit,
    );
    return rows.map(AttendanceRecord.fromMap).toList();
  }

  Future<AttendanceRecord?> latestForClassBlock(String classBlockId) async {
    final db = await _db.database;
    final rows = await db.query(
      'attendance_record',
      where: 'class_block_id = ?',
      whereArgs: [classBlockId],
      orderBy: 'recorded_at DESC',
      limit: 1,
    );
    if (rows.isEmpty) return null;
    return AttendanceRecord.fromMap(rows.first);
  }

  /// Scans for one class meeting recorded at or after [sinceUtcIso]
  /// (start of today), oldest first.
  Future<List<AttendanceRecord>> scansForBlockSince(
    String classBlockId,
    String sinceUtcIso,
  ) async {
    final db = await _db.database;
    final rows = await db.query(
      'attendance_record',
      where: 'class_block_id = ? AND recorded_at >= ?',
      whereArgs: [classBlockId, sinceUtcIso],
      orderBy: 'recorded_at ASC',
    );
    return rows.map(AttendanceRecord.fromMap).toList();
  }

  /// Class meetings this faculty member timed in to since [sinceUtcIso]
  /// with no time out yet, newest first.
  Future<List<String>> openTimeInBlocks(
    String facultyId,
    String sinceUtcIso,
  ) async {
    final db = await _db.database;
    final rows = await db.rawQuery(
      'SELECT i.class_block_id AS id FROM attendance_record i '
      "WHERE i.faculty_id = ? AND i.scan_type = 'In' AND i.recorded_at >= ? "
      "AND i.status NOT IN ('Absent', 'NotVisited') "
      'AND NOT EXISTS (SELECT 1 FROM attendance_record o '
      "WHERE o.class_block_id = i.class_block_id AND o.scan_type = 'Out' "
      'AND o.recorded_at >= ?) '
      'ORDER BY i.recorded_at DESC',
      [facultyId, sinceUtcIso, sinceUtcIso],
    );
    return rows.map((r) => (r['id'] ?? '').toString()).toList();
  }

  Future<int> pendingCount() async {
    final db = await _db.database;
    final result = await db.rawQuery(
      'SELECT COUNT(*) AS c FROM attendance_record '
      'WHERE sync_status = ? OR sync_status = ?',
      [AppConstants.syncPending, AppConstants.syncFailed],
    );
    return (result.first['c'] as num?)?.toInt() ?? 0;
  }
}
