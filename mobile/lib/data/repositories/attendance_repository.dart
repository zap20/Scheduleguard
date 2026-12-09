import 'dart:convert';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:uuid/uuid.dart';

import '../../core/constants.dart';
import '../../core/result.dart';
import '../local/daos/attendance_dao.dart';
import '../models/attendance_record.dart';
import '../models/attendance_sync_result.dart';
import '../remote/sync_api.dart';

/// Local-first attendance writes + upstream sync of pending rows only.
class AttendanceRepository {
  AttendanceRepository({
    required AttendanceDao dao,
    required SyncApi syncApi,
    Connectivity? connectivity,
  })  : _dao = dao,
        _syncApi = syncApi,
        _connectivity = connectivity ?? Connectivity();

  final AttendanceDao _dao;
  final SyncApi _syncApi;
  final Connectivity _connectivity;
  final _uuid = const Uuid();

  static const int syncChunkSize = 50;

  bool _syncInFlight = false;

  Future<Result<AttendanceRecord>> capture({
    required String facultyId,
    required String classBlockId,
    required String checkerId,
    required String status,
    String scanType = AppConstants.scanIn,
    String? deviceMeta,
    DateTime? recordedAt,
  }) async {
    if (facultyId.isEmpty || classBlockId.isEmpty || checkerId.isEmpty) {
      return const Failure(
        'facultyId, classBlockId, and checkerId are required',
      );
    }
    final isOut = scanType == AppConstants.scanOut;
    final allowed = isOut
        ? const ['Present', AppConstants.statusEarlyOut]
        : const [
            ...AppConstants.attendanceStatuses,
            AppConstants.statusNotVisited,
          ];
    if (!allowed.contains(status)) {
      return Failure('Invalid status: $status');
    }

    // Whether the phone had a network connection when the checker saved this,
    // so HR can see which records were made offline and synced later.
    final offline = !await hasConnectivity;
    final record = AttendanceRecord(
      localId: _uuid.v4(),
      serverId: null,
      facultyId: facultyId,
      classBlockId: classBlockId,
      checkerId: checkerId,
      status: status,
      scanType: isOut ? AppConstants.scanOut : AppConstants.scanIn,
      recordedAt: (recordedAt ?? DateTime.now()).toUtc().toIso8601String(),
      deviceMeta: _withOfflineFlag(deviceMeta, offline),
      syncStatus: AppConstants.syncPending,
    );
    await _dao.insertAttendance(record);
    return Success(record);
  }

  Future<List<AttendanceRecord>> pending() => _dao.getPendingAttendance();

  Future<int> pendingCount() => _dao.pendingCount();

  Future<AttendanceRecord?> latestForClassBlock(String classBlockId) =>
      _dao.latestForClassBlock(classBlockId);

  /// Start of the device's today, as a UTC ISO string (how recorded_at is stored).
  static String startOfTodayUtcIso([DateTime? now]) {
    final n = now ?? DateTime.now();
    return DateTime(n.year, n.month, n.day).toUtc().toIso8601String();
  }

  /// Today's scans for one class meeting on this phone, oldest first.
  Future<List<AttendanceRecord>> todaysScans(String classBlockId) =>
      _dao.scansForBlockSince(classBlockId, startOfTodayUtcIso());

  /// Meetings this faculty member timed in to today with no time out yet.
  Future<List<String>> openTimeInBlocksToday(String facultyId) =>
      _dao.openTimeInBlocks(facultyId, startOfTodayUtcIso());

  /// Status for a time out at [at]: EarlyOut when more than the grace before
  /// [endTime] ("HH:MM"), otherwise Present. Also returns the minutes early.
  static ({String status, int minutesEarly}) timeOutStatus(
    String endTime,
    DateTime at,
  ) {
    final parts = endTime.trim().split(':');
    final h = parts.isNotEmpty ? int.tryParse(parts[0]) : null;
    final m = parts.length > 1 ? int.tryParse(parts[1]) : null;
    if (h == null || m == null) return (status: 'Present', minutesEarly: 0);
    final early = (h * 60 + m) - (at.hour * 60 + at.minute);
    if (early > AppConstants.earlyOutGraceMinutes) {
      return (status: AppConstants.statusEarlyOut, minutesEarly: early);
    }
    return (status: 'Present', minutesEarly: early > 0 ? early : 0);
  }

  /// Adds "offline": true/false to the device meta JSON (or starts one).
  static String _withOfflineFlag(String? deviceMeta, bool offline) {
    Map<String, dynamic> meta = {};
    if (deviceMeta != null && deviceMeta.trim().isNotEmpty) {
      try {
        final decoded = jsonDecode(deviceMeta);
        if (decoded is Map) {
          meta = Map<String, dynamic>.from(decoded);
        } else {
          meta = {'note': deviceMeta};
        }
      } catch (_) {
        meta = {'note': deviceMeta};
      }
    }
    meta['offline'] = offline;
    return jsonEncode(meta);
  }

  Future<bool> get hasConnectivity async {
    final result = await _connectivity.checkConnectivity();
    return result.any((r) => r != ConnectivityResult.none);
  }

  /// Push pending/failed local attendance rows. Never uploads faculty/class_block.
  ///
  /// Offline or empty queue → early return with **no** network call.
  /// Total network failure → rows stay `pending` (no data loss).
  Future<AttendanceSyncReport> syncPendingAttendance() async {
    if (!await hasConnectivity) {
      return const AttendanceSyncReport(
        attempted: 0,
        synced: 0,
        failed: 0,
        skippedOffline: true,
        skippedEmpty: false,
      );
    }

    final pending = await _dao.getPendingAttendance();
    if (pending.isEmpty) {
      return const AttendanceSyncReport(
        attempted: 0,
        synced: 0,
        failed: 0,
        skippedOffline: false,
        skippedEmpty: true,
      );
    }

    if (_syncInFlight) {
      return AttendanceSyncReport(
        attempted: 0,
        synced: 0,
        failed: 0,
        skippedOffline: false,
        skippedEmpty: false,
        networkError: 'Sync already in progress',
      );
    }

    _syncInFlight = true;
    var synced = 0;
    var failed = 0;

    try {
      for (var i = 0; i < pending.length; i += syncChunkSize) {
        final end = (i + syncChunkSize > pending.length)
            ? pending.length
            : i + syncChunkSize;
        final chunk = pending.sublist(i, end);

        final push = await _syncApi.pushAttendance(chunk);
        if (push is Failure<List<AttendanceSyncResult>>) {
          // Total network / transport failure for this chunk — leave pending.
          return AttendanceSyncReport(
            attempted: pending.length,
            synced: synced,
            failed: failed,
            skippedOffline: false,
            skippedEmpty: false,
            networkError: push.message,
          );
        }

        final results = (push as Success<List<AttendanceSyncResult>>).data;
        final byLocal = {
          for (final r in results)
            if (r.localId.isNotEmpty) r.localId: r,
        };

        for (final row in chunk) {
          final result = byLocal[row.localId];
          if (result == null) {
            await _dao.markFailed(row.localId, 'Not acknowledged by server');
            failed++;
            continue;
          }
          if (result.isOk &&
              result.serverId != null &&
              result.serverId!.isNotEmpty) {
            await _dao.markSynced(row.localId, result.serverId!);
            synced++;
          } else {
            await _dao.markFailed(
              row.localId,
              result.message ?? 'Sync error',
            );
            failed++;
          }
        }
      }

      return AttendanceSyncReport(
        attempted: pending.length,
        synced: synced,
        failed: failed,
        skippedOffline: false,
        skippedEmpty: false,
      );
    } finally {
      _syncInFlight = false;
    }
  }
}
