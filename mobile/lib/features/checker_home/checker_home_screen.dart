import 'dart:async';
import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import 'package:uuid/uuid.dart';

import '../../app_scope.dart';
import '../../core/constants.dart';
import '../../core/result.dart';
import '../../data/models/class_block.dart';
import '../../data/models/faculty.dart';
import '../../core/attendance_colors.dart';
import '../../data/remote/schedule_api.dart';
import '../../data/repositories/checker_repository.dart';
import '../attendance_capture/attendance_capture_screen.dart';
import '../faculty_scan/faculty_scan_screen.dart';
import '../schedule/mark_class_dialog.dart';
import '../sync_status/sync_status_screen.dart';

class CheckerHomeScreen extends StatefulWidget {
  const CheckerHomeScreen({
    super.key,
    required this.onLogout,
    this.embeddedInShell = false,
    this.onOpenScan,
    this.onOpenReports,
    this.onOpenRoomSchedule,
    this.onOpenSync,
    this.onPendingChanged,
  });

  final VoidCallback onLogout;
  final bool embeddedInShell;
  final VoidCallback? onOpenScan;
  final VoidCallback? onOpenReports;
  final VoidCallback? onOpenRoomSchedule;
  final VoidCallback? onOpenSync;
  final ValueChanged<int>? onPendingChanged;

  @override
  State<CheckerHomeScreen> createState() => _CheckerHomeScreenState();
}

class _CheckerHomeScreenState extends State<CheckerHomeScreen>
    with WidgetsBindingObserver {
  List<ClassBlock> _blocks = [];
  final Map<String, Faculty> _facultyById = {};
  int _pending = 0;
  bool _loading = true;
  String? _banner;
  /// Redraws the list each minute so finished classes drop off on their own.
  Timer? _clock;

  /// Meetings scanned on this phone today and not synced yet.
  final Set<String> _scannedHere = {};

  /// Meetings scanned on this phone today that already synced. Only used while
  /// the server's attendance has not loaded (offline); online the server wins.
  final Set<String> _syncedHere = {};
  bool _serverLoaded = false;

  /// This week's server attendance by schedule id (scans from any phone).
  Map<String, String> _serverWeek = {};
  bool _marking = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    WidgetsBinding.instance.addPostFrameCallback((_) => _loadLocal());
    _clock = Timer.periodic(const Duration(minutes: 1), (_) {
      if (mounted) setState(() {});
    });
  }

  @override
  void dispose() {
    _clock?.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _refreshPendingBadge();
    }
  }

  Future<void> _loadLocal() async {
    final scope = AppScope.of(context);
    setState(() {
      _loading = true;
      _banner = null;
    });

    final today = CheckerRepository.weekdayName();
    final local = await scope.checkerRepository.todaysBlocksLocal();
    final pending = await scope.attendanceDao.pendingCount();
    final facultyMap = await _resolveFaculty(scope, local);
    final scannedHere = <String>{};
    final syncedHere = <String>{};
    for (final b in local) {
      final scans = await scope.attendanceRepository.todaysScans(b.id);
      if (scans.any((s) => s.isPendingSync)) {
        scannedHere.add(b.id);
      } else if (scans.isNotEmpty) {
        syncedHere.add(b.id);
      }
    }

    if (!mounted) return;
    setState(() {
      _blocks = local;
      _scannedHere
        ..clear()
        ..addAll(scannedHere);
      _syncedHere
        ..clear()
        ..addAll(syncedHere);
      _facultyById
        ..clear()
        ..addAll(facultyMap);
      _pending = pending;
      _loading = false;
      if (local.isEmpty) {
        _banner =
            'No class blocks cached for $today. '
            'Pull down to refresh when online (fills read-only caches).';
      }
    });
    widget.onPendingChanged?.call(pending);
    unawaited(_loadServerWeek());
  }

  /// Scans other checkers already synced. Offline, only this phone's scans count.
  Future<void> _loadServerWeek() async {
    final scope = AppScope.of(context);
    final api = ScheduleApi(scope.http);
    // Keep a saved copy of the weekly schedule for offline use.
    unawaited(scope.weeklyScheduleCache.prefetch(api));
    final res = await api.fetchWeekAttendance();
    if (!mounted || res is! Success<Map<String, String>>) return;
    setState(() {
      _serverWeek = res.data;
      _serverLoaded = true;
    });
  }

  Future<void> _pullCachesThenLocal() async {
    final scope = AppScope.of(context);
    setState(() => _banner = null);
    final refresh = await scope.checkerRepository.refreshCachesFromRemote();
    await _loadLocal();
    if (!mounted) return;
    if (refresh is Failure) {
      setState(() => _banner = (refresh as Failure).message);
    }
  }

  Future<void> _refreshPendingBadge() async {
    final pending = await AppScope.of(context).attendanceDao.pendingCount();
    if (!mounted) return;
    setState(() => _pending = pending);
    widget.onPendingChanged?.call(pending);
  }

  Future<Map<String, Faculty>> _resolveFaculty(
    AppScope scope,
    List<ClassBlock> blocks,
  ) async {
    final map = <String, Faculty>{};
    for (final b in blocks) {
      final fid = b.facultyId;
      if (fid == null || fid.isEmpty || map.containsKey(fid)) continue;
      final f = await scope.facultyDao.getById(fid);
      if (f != null) map[fid] = f;
    }
    return map;
  }

  Future<void> _openCapture(ClassBlock block) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => AttendanceCaptureScreen(classBlockId: block.id),
      ),
    );
    await _loadLocal();
  }

  Future<void> _openScan() async {
    if (widget.onOpenScan != null) {
      widget.onOpenScan!();
      return;
    }
    await Navigator.of(context).push(
      MaterialPageRoute(builder: (_) => const FacultyScanScreen()),
    );
    await _loadLocal();
  }

  /// "07:00", "7:00 PM" or "19:00:00" → minutes after midnight.
  static int? _minutes(String raw) {
    final m = RegExp(r'^\s*(\d{1,2}):(\d{2})(?::\d{2})?\s*([AaPp][Mm])?')
        .firstMatch(raw);
    if (m == null) return null;
    var h = int.parse(m.group(1)!);
    final min = int.parse(m.group(2)!);
    final ampm = m.group(3)?.toUpperCase();
    if (ampm == 'PM' && h < 12) h += 12;
    if (ampm == 'AM' && h == 12) h = 0;
    return h * 60 + min;
  }

  /// Classes going on right now: started, and not yet at their end time
  /// (a class ending at 3:30 is gone at 3:30).
  List<ClassBlock> _inProgress(DateTime now) {
    final t = now.hour * 60 + now.minute;
    return _blocks.where((b) {
      final start = _minutes(b.startTime);
      final end = _minutes(b.endTime);
      if (start == null || end == null) return false;
      return start <= t && t < end;
    }).toList();
  }

  /// Today's classes that have ended with no scan on this phone or on the server.
  List<ClassBlock> _missed(DateTime now) {
    final t = now.hour * 60 + now.minute;
    return _blocks.where((b) {
      final end = _minutes(b.endTime);
      if (end == null || end > t) return false;
      if (b.facultyId == null || b.facultyId!.isEmpty) return false;
      if (_scannedHere.contains(b.id)) return false;
      if (!_serverLoaded && _syncedHere.contains(b.id)) return false;
      if (_serverWeek.containsKey(b.scheduleId ?? b.id)) return false;
      return true;
    }).toList()
      ..sort((a, b) => (_minutes(a.startTime) ?? 0).compareTo(_minutes(b.startTime) ?? 0));
  }

  static DateTime? _todayAt(String time) {
    final m = _minutes(time);
    if (m == null) return null;
    final now = DateTime.now();
    return DateTime(now.year, now.month, now.day, m ~/ 60, m % 60);
  }

  String _facultyName(ClassBlock b) => b.facultyId == null || b.facultyId!.isEmpty
      ? 'TBF'
      : (_facultyById[b.facultyId!]?.name ?? b.facultyId!);

  /// Marks every missed class at once as [status] (Absent or NotVisited).
  /// Sent as one bulk batch so HR can review the marks together.
  Future<void> _markMissed(List<ClassBlock> missed, String status) async {
    final scope = AppScope.of(context);
    final user = scope.authRepository.currentUser;
    if (user == null || missed.isEmpty) return;
    final notVisited = status == AppConstants.statusNotVisited;
    final list = missed
        .map((b) => '• ${b.startTime}–${b.endTime} · ${b.room.isEmpty ? "No room" : b.room} · ${_facultyName(b)} · ${b.subject}')
        .join('\n');

    String? reason;
    if (notVisited) {
      reason = await showDialog<String>(
        context: context,
        builder: (_) => _BulkNotVisitedDialog(count: missed.length, list: list),
      );
      if (reason == null) return;
    } else {
      final ok = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text('Mark ${missed.length} absent?'),
          content: SingleChildScrollView(
            child: Text(
              'These classes ended today with no scan:\n\n$list'
              '\n\nA real scan synced later for the same class keeps its time in.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.of(ctx).pop(false),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: () => Navigator.of(ctx).pop(true),
              child: const Text('Mark absent'),
            ),
          ],
        ),
      );
      if (ok != true) return;
    }
    if (!mounted) return;

    setState(() => _marking = true);
    final batch = const Uuid().v4();
    var saved = 0;
    for (final b in missed) {
      final res = await scope.attendanceRepository.capture(
        facultyId: b.facultyId!,
        classBlockId: b.id,
        checkerId: user.uid,
        status: status,
        deviceMeta: jsonEncode({
          'scan': 'mark_missed',
          'mode': 'bulk',
          'batch': batch,
          'reason': ?reason,
        }),
        // Dated at the class start, like a mark from the weekly schedule.
        recordedAt: _todayAt(b.startTime),
      );
      if (res is Success) saved++;
    }
    if (!mounted) return;
    setState(() => _marking = false);
    await _loadLocal();
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          '$saved marked ${notVisited ? 'not visited' : 'absent'} · pending sync',
        ),
      ),
    );
  }

  Widget _missedSection(List<ClassBlock> missed) {
    final theme = Theme.of(context);
    final red = AttendanceColors.absent;
    return Container(
      margin: const EdgeInsets.only(top: 8, bottom: 8),
      decoration: BoxDecoration(
        color: Color.lerp(theme.colorScheme.surface, red, 0.07),
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: red.withValues(alpha: 0.35)),
      ),
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              'Missed classes · ${missed.length}',
              style: theme.textTheme.titleMedium,
            ),
            const SizedBox(height: 2),
            Text(
              'Ended today with no scan.',
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 8),
            ...missed.map(
              (b) => Padding(
                padding: const EdgeInsets.only(bottom: 8),
                child: Text.rich(
                  TextSpan(
                    children: [
                      TextSpan(
                        text: '${b.startTime}–${b.endTime} · '
                            '${b.room.isEmpty ? "No room" : b.room}\n',
                        style: const TextStyle(fontWeight: FontWeight.w600),
                      ),
                      TextSpan(text: '${_facultyName(b)} · ${b.displayTitle}'),
                    ],
                  ),
                  style: theme.textTheme.bodyMedium,
                ),
              ),
            ),
            const SizedBox(height: 8),
            Row(
              children: [
                Expanded(
                  child: FilledButton.icon(
                    style: FilledButton.styleFrom(
                      backgroundColor: AttendanceColors.of('Absent'),
                    ),
                    onPressed: _marking
                        ? null
                        : () => _markMissed(missed, AppConstants.statusAbsent),
                    icon: const Icon(Icons.event_busy),
                    label: Text(_marking ? 'Saving…' : 'Absent'),
                  ),
                ),
                const SizedBox(width: 8),
                Expanded(
                  child: FilledButton.icon(
                    style: FilledButton.styleFrom(
                      backgroundColor:
                          AttendanceColors.of(AppConstants.statusNotVisited),
                    ),
                    onPressed: _marking
                        ? null
                        : () => _markMissed(
                              missed,
                              AppConstants.statusNotVisited,
                            ),
                    icon: const Icon(Icons.directions_walk),
                    label: Text(_marking ? 'Saving…' : 'Not visited'),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 4),
            Text(
              'Marks all ${missed.length} at once. Not visited needs a reason.',
              style: theme.textTheme.bodySmall,
            ),
          ],
        ),
      ),
    );
  }

  Widget _body() {
    final user = AppScope.of(context).authRepository.currentUser;
    final deviceNow = DateTime.now();
    final todayLabel = DateFormat.yMMMEd().format(deviceNow);
    final weekday = CheckerRepository.weekdayName(deviceNow);
    final nowLabel = DateFormat.jm().format(deviceNow);
    final current = _inProgress(deviceNow);
    final missed = _loading ? const <ClassBlock>[] : _missed(deviceNow);

    return RefreshIndicator(
      onRefresh: _pullCachesThenLocal,
      child: ListView(
        physics: const AlwaysScrollableScrollPhysics(),
        padding: const EdgeInsets.all(16),
        children: [
          Row(
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      user?.fullName ?? 'Checker',
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    Text('$todayLabel · $weekday'),
                  ],
                ),
              ),
              _PendingBadge(count: _pending),
            ],
          ),
          const SizedBox(height: 16),
          FilledButton.icon(
            onPressed: _openScan,
            icon: const Icon(Icons.qr_code_scanner),
            label: const Text('Scan faculty QR'),
          ),
          const SizedBox(height: 8),
          Text(
            'Scan the faculty ID QR (school ID number), then record attendance offline. '
            'Open the drawer for reports and room schedules.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
          if (widget.embeddedInShell) ...[
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                if (widget.onOpenReports != null)
                  OutlinedButton.icon(
                    onPressed: widget.onOpenReports,
                    icon: const Icon(Icons.analytics_outlined, size: 18),
                    label: const Text('Reports'),
                  ),
                if (widget.onOpenRoomSchedule != null)
                  OutlinedButton.icon(
                    onPressed: widget.onOpenRoomSchedule,
                    icon: const Icon(Icons.calendar_view_week_outlined,
                        size: 18),
                    label: const Text('Weekly schedule'),
                  ),
              ],
            ),
          ],
          if (_banner != null) ...[
            const SizedBox(height: 12),
            Material(
              color: Theme.of(context).colorScheme.secondaryContainer,
              borderRadius: BorderRadius.circular(12),
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Text(_banner!),
              ),
            ),
          ],
          if (missed.isNotEmpty) ...[
            const SizedBox(height: 16),
            _missedSection(missed),
          ],
          const SizedBox(height: 24),
          Text(
            'Meetings now · $nowLabel',
            style: Theme.of(context).textTheme.titleMedium,
          ),
          const SizedBox(height: 4),
          Text(
            'Classes going on right now (${_blocks.length} today in total). '
            'A class leaves this list when its end time is reached.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
          const SizedBox(height: 12),
          if (_loading)
            const Center(
              child: Padding(
                padding: EdgeInsets.all(24),
                child: CircularProgressIndicator(),
              ),
            )
          else if (_blocks.isEmpty)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 32),
              child: Text('No class blocks to show for today.'),
            )
          else if (current.isEmpty)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 32),
              child: Text('No classes going on at $nowLabel.'),
            )
          else
            ...current.map((b) {
              final facultyName = b.facultyId == null || b.facultyId!.isEmpty
                  ? 'TBF'
                  : (_facultyById[b.facultyId!]?.name ?? b.facultyId!);
              return _BlockCard(
                block: b,
                facultyName: facultyName,
                onTap: () => _openCapture(b),
              );
            }),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    if (widget.embeddedInShell) {
      return _body();
    }
    return Scaffold(
      appBar: AppBar(
        title: const Text('Checker'),
        actions: [
          IconButton(
            tooltip: 'Pending sync',
            onPressed: () async {
              if (widget.onOpenSync != null) {
                widget.onOpenSync!();
                return;
              }
              await Navigator.of(context).push(
                MaterialPageRoute(builder: (_) => const SyncStatusScreen()),
              );
              await _loadLocal();
            },
            icon: Badge(
              isLabelVisible: _pending > 0,
              label: Text('$_pending'),
              child: const Icon(Icons.cloud_sync_outlined),
            ),
          ),
          IconButton(
            tooltip: 'Sign out',
            onPressed: () async {
              await AppScope.of(context).authRepository.logout();
              widget.onLogout();
            },
            icon: const Icon(Icons.logout),
          ),
        ],
      ),
      body: _body(),
    );
  }
}

class _PendingBadge extends StatelessWidget {
  const _PendingBadge({required this.count});

  final int count;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final active = count > 0;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
      decoration: BoxDecoration(
        color: active
            ? theme.colorScheme.tertiaryContainer
            : theme.colorScheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(999),
      ),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          Icon(
            Icons.pending_actions,
            size: 18,
            color: active
                ? theme.colorScheme.onTertiaryContainer
                : theme.colorScheme.onSurfaceVariant,
          ),
          const SizedBox(width: 6),
          Text(
            active ? '$count pending' : 'All synced',
            style: theme.textTheme.labelLarge?.copyWith(
              color: active
                  ? theme.colorScheme.onTertiaryContainer
                  : theme.colorScheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}

class _BlockCard extends StatelessWidget {
  const _BlockCard({
    required this.block,
    required this.facultyName,
    required this.onTap,
  });

  final ClassBlock block;
  final String facultyName;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Card(
      margin: const EdgeInsets.only(bottom: 10),
      child: ListTile(
        onTap: onTap,
        title: Text(block.displayTitle),
        subtitle: Text(
          '$facultyName\n'
          '${block.scheduleTime.isEmpty ? "—" : block.scheduleTime} · '
          '${block.room.isEmpty ? "—" : block.room}',
        ),
        isThreeLine: true,
        trailing: const Icon(Icons.chevron_right),
      ),
    );
  }
}


/// Asks for one reason that applies to every class in a bulk Not visited mark.
class _BulkNotVisitedDialog extends StatefulWidget {
  const _BulkNotVisitedDialog({required this.count, required this.list});

  final int count;
  final String list;

  @override
  State<_BulkNotVisitedDialog> createState() => _BulkNotVisitedDialogState();
}

class _BulkNotVisitedDialogState extends State<_BulkNotVisitedDialog> {
  final _reason = TextEditingController();
  static const _minReason = 5;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final ok = _reason.text.trim().length >= _minReason;
    return AlertDialog(
      title: Text('Mark ${widget.count} not visited?'),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(widget.list, style: theme.textTheme.bodySmall),
            const SizedBox(height: 12),
            Text(
              'Why were these classes not visited? HR reviews this reason. '
              'It is saved on every class above.',
              style: theme.textTheme.bodyMedium,
            ),
            const SizedBox(height: 8),
            TextField(
              controller: _reason,
              autofocus: true,
              maxLength: 255,
              minLines: 2,
              maxLines: 4,
              decoration: const InputDecoration(
                border: OutlineInputBorder(),
                hintText: 'e.g. Called to a meeting with the dean',
              ),
              onChanged: (_) => setState(() {}),
            ),
            Wrap(
              spacing: 6,
              runSpacing: 6,
              children: [
                for (final sug in markReasonSuggestions)
                  ActionChip(
                    label: Text(sug),
                    onPressed: () => setState(() {
                      _reason.text = sug;
                      _reason.selection = TextSelection.collapsed(
                        offset: sug.length,
                      );
                    }),
                  ),
              ],
            ),
            if (!ok)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  'Write at least $_minReason characters.',
                  style: theme.textTheme.bodySmall,
                ),
              ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const Text('Cancel'),
        ),
        FilledButton(
          style: FilledButton.styleFrom(
            backgroundColor: AttendanceColors.of(AppConstants.statusNotVisited),
          ),
          onPressed:
              ok ? () => Navigator.of(context).pop(_reason.text.trim()) : null,
          child: const Text('Save not visited'),
        ),
      ],
    );
  }
}
