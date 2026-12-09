import 'dart:convert';

import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import '../../app_scope.dart';
import '../../core/attendance_colors.dart';
import '../../core/constants.dart';
import '../../core/result.dart';
import '../room_schedule/weekly_schedule_grid.dart' show meetingRoomLabel;

/// Quick reasons a checker can tap for Not visited.
const markReasonSuggestions = [
  'Checking another floor or building',
  'Called to a meeting',
  'Personal emergency',
  'Ran out of time on my rounds',
];


/// Checker taps a class in the weekly schedule: for a class this week that has
/// ended with no scan, choose "Mark absent" or "Did not visit".
///
/// Returns schedule uid → saved color key (Absent / NotVisited), or null.
Future<MapEntry<String, String>?> showMarkClassDialog(
  BuildContext context, {
  required List<Map<String, dynamic>> meetings,
  required Map<String, String> attendance,
}) async {
  if (meetings.isEmpty) return null;
  var meeting = meetings.first;
  if (meetings.length > 1) {
    final picked = await showDialog<Map<String, dynamic>>(
      context: context,
      builder: (ctx) => SimpleDialog(
        title: const Text('Which class?'),
        children: [
          for (final m in meetings)
            SimpleDialogOption(
              onPressed: () => Navigator.of(ctx).pop(m),
              child: Text(_title(m)),
            ),
        ],
      ),
    );
    if (picked == null) return null;
    meeting = picked;
  }
  if (!context.mounted) return null;
  final status = await showDialog<String>(
    context: context,
    builder: (_) => _MarkClassDialog(meeting: meeting, attendance: attendance),
  );
  if (status == null) return null;
  return MapEntry((meeting['uid'] ?? '').toString(), status);
}

String _title(Map<String, dynamic> m) {
  final code = (m['subjectCode'] ?? m['subjectName'] ?? 'Class').toString();
  final fac = (m['facultyName'] ?? m['instructor'] ?? 'TBF').toString();
  return '${m['startTime'] ?? ''}–${m['endTime'] ?? ''} · $code · $fac';
}

const _days = [
  'monday',
  'tuesday',
  'wednesday',
  'thursday',
  'friday',
  'saturday',
  'sunday',
];

/// This week's date of a weekday name ("Tuesday" / "Tue"), weeks start Monday.
DateTime? _dateThisWeek(String day, DateTime now) {
  final d = day.trim().toLowerCase();
  final idx = _days.indexWhere((x) => d.isNotEmpty && x.startsWith(d.length >= 3 ? d.substring(0, 3) : d));
  if (idx < 0) return null;
  final monday = DateTime(now.year, now.month, now.day)
      .subtract(Duration(days: now.weekday - 1));
  return DateTime(monday.year, monday.month, monday.day + idx);
}

/// "07:00", "19:00:00" or "7:00 PM" on [date].
DateTime? _at(DateTime date, String raw) {
  final m = RegExp(r'^\s*(\d{1,2}):(\d{2})(?::\d{2})?\s*([AaPp][Mm])?')
      .firstMatch(raw);
  if (m == null) return null;
  var h = int.parse(m.group(1)!);
  final min = int.parse(m.group(2)!);
  final ampm = m.group(3)?.toUpperCase();
  if (ampm == 'PM' && h < 12) h += 12;
  if (ampm == 'AM' && h == 12) h = 0;
  return DateTime(date.year, date.month, date.day, h, min);
}

class _MarkClassDialog extends StatefulWidget {
  const _MarkClassDialog({required this.meeting, required this.attendance});

  final Map<String, dynamic> meeting;
  final Map<String, String> attendance;

  @override
  State<_MarkClassDialog> createState() => _MarkClassDialogState();
}

class _MarkClassDialogState extends State<_MarkClassDialog> {
  bool _checking = true;
  bool _saving = false;
  bool _scannedHere = false;
  String? _error;

  /// "Did not visit" asks why before saving.
  bool _askReason = false;
  final _reason = TextEditingController();
  static const _minReason = 5;
  static const _suggestions = markReasonSuggestions;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Map<String, dynamic> get m => widget.meeting;
  String get _uid => (m['uid'] ?? '').toString();
  String get _facultyId => (m['facultyId'] ?? '').toString();

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _checkLocal());
  }

  /// Scans saved on this phone since the class day that have not synced yet.
  /// Synced ones are already in the server attendance shown on the grid.
  Future<void> _checkLocal() async {
    final date = _dateThisWeek((m['day'] ?? '').toString(), DateTime.now());
    var found = false;
    if (date != null && _uid.isNotEmpty) {
      final scans = await AppScope.of(context)
          .attendanceDao
          .scansForBlockSince(_uid, date.toUtc().toIso8601String());
      found = scans.any((s) => s.isPendingSync);
    }
    if (!mounted) return;
    setState(() {
      _scannedHere = found;
      _checking = false;
    });
  }

  Future<void> _save(String status, {String? reason}) async {
    final scope = AppScope.of(context);
    final user = scope.authRepository.currentUser;
    final now = DateTime.now();
    final date = _dateThisWeek((m['day'] ?? '').toString(), now);
    final start = date == null ? null : _at(date, (m['startTime'] ?? '').toString());
    if (user == null || start == null) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    final res = await scope.attendanceRepository.capture(
      facultyId: _facultyId,
      classBlockId: _uid,
      checkerId: user.uid,
      status: status,
      deviceMeta: jsonEncode({
        'scan': 'weekly_schedule_mark',
        // One class marked on its own (HR reviews single and bulk marks apart).
        'mode': 'single',
        'reason': ?reason,
      }),
      recordedAt: start,
    );
    if (!mounted) return;
    if (res is Failure) {
      setState(() {
        _saving = false;
        _error = (res as Failure).message;
      });
      return;
    }
    Navigator.of(context).pop(status);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final now = DateTime.now();
    final date = _dateThisWeek((m['day'] ?? '').toString(), now);
    final end = date == null ? null : _at(date, (m['endTime'] ?? '').toString());
    final recorded = widget.attendance[_uid];
    final ended = end != null && !end.isAfter(now);
    final start = date == null ? null : _at(date, (m['startTime'] ?? '').toString());
    final started = start != null && !start.isAfter(now);
    // Going on now: the checker is at the room and the faculty member is not.
    final ongoing = started && !ended;

    String? note;
    if (_facultyId.isEmpty) {
      note = 'No faculty member is assigned to this class.';
    } else if (recorded == 'OnLeave') {
      note = 'The faculty member is on leave (added by HR). Nothing to mark.';
    } else if (recorded != null) {
      note = 'Already recorded this week: ${AttendanceColors.label(recorded)}.';
    } else if (_scannedHere) {
      note = 'Already scanned on this phone (waiting to sync).';
    } else if (!started) {
      note = 'This class has not started yet.';
    }
    final canMark = note == null && !_checking;

    if (_askReason) return _reasonDialog(theme);

    final dayLabel = date == null ? (m['day'] ?? '').toString() : DateFormat.MMMEd().format(date);
    final room = meetingRoomLabel(m);

    return AlertDialog(
      title: Text((m['subjectCode'] ?? m['subjectName'] ?? 'Class').toString()),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text((m['facultyName'] ?? m['instructor'] ?? 'TBF').toString(),
              style: theme.textTheme.titleSmall),
          const SizedBox(height: 2),
          Text(
            '$dayLabel · ${m['startTime'] ?? ''}–${m['endTime'] ?? ''}'
            '${room.isEmpty ? '' : ' · $room'}',
          ),
          if (recorded != null) ...[
            const SizedBox(height: 8),
            AttendanceChip(recorded),
          ],
          const SizedBox(height: 12),
          if (_checking)
            const LinearProgressIndicator()
          else if (note != null)
            Text(note, style: theme.textTheme.bodySmall)
          else if (ongoing)
            Text(
              'This class is going on now. If the faculty member is not in '
              'the room, mark them absent.\n\n'
              'If they arrive later, scan their QR as usual: the scan replaces '
              'the absence and counts as Late (or Present within the grace '
              'period).',
              style: theme.textTheme.bodySmall,
            )
          else
            Text(
              'No scan for this class. Was the faculty member absent, or did '
              'you not visit at that time?\n\n'
              '• Mark absent: counts the whole class as absent.\n'
              '• Did not visit: nothing is counted, and the class is not '
              'auto-marked absent later.',
              style: theme.textTheme.bodySmall,
            ),
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
          ],
        ],
      ),
      actions: [
        TextButton(
          onPressed: _saving ? null : () => Navigator.of(context).pop(),
          child: Text(canMark ? 'Cancel' : 'Close'),
        ),
        if (canMark) ...[
          if (!ongoing)
            OutlinedButton(
            onPressed: _saving
                ? null
                : () => setState(() {
                      _askReason = true;
                      _error = null;
                    }),
            style: OutlinedButton.styleFrom(
              foregroundColor: AttendanceColors.notVisited,
            ),
            child: const Text('Did not visit'),
          ),
          FilledButton(
            onPressed: _saving ? null : () => _save('Absent'),
            style: FilledButton.styleFrom(
              backgroundColor: AttendanceColors.absent,
            ),
            child: const Text('Mark absent'),
          ),
        ],
      ],
    );
  }

  Widget _reasonDialog(ThemeData theme) {
    final text = _reason.text.trim();
    final valid = text.length >= _minReason;
    final faculty = (m['facultyName'] ?? m['instructor'] ?? 'TBF').toString();
    return AlertDialog(
      title: const Text('Why did you not visit?'),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              '$faculty · ${m['startTime'] ?? ''}–${m['endTime'] ?? ''}',
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _reason,
              autofocus: true,
              minLines: 2,
              maxLines: 4,
              maxLength: 255,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(
                labelText: 'Reason (required)',
                hintText: 'e.g. I was checking rooms in another building',
                border: OutlineInputBorder(),
              ),
              onChanged: (_) => setState(() {}),
            ),
            Wrap(
              spacing: 6,
              runSpacing: 2,
              children: [
                for (final sug in _suggestions)
                  ActionChip(
                    label: Text(sug, style: theme.textTheme.labelSmall),
                    visualDensity: VisualDensity.compact,
                    onPressed: () => setState(() {
                      _reason.text = sug;
                      _reason.selection = TextSelection.collapsed(
                        offset: sug.length,
                      );
                    }),
                  ),
              ],
            ),
            if (!valid && text.isNotEmpty) ...[
              const SizedBox(height: 6),
              Text(
                'Please write at least $_minReason characters.',
                style: TextStyle(color: theme.colorScheme.error, fontSize: 12),
              ),
            ],
            if (_error != null) ...[
              const SizedBox(height: 8),
              Text(_error!, style: TextStyle(color: theme.colorScheme.error)),
            ],
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: _saving ? null : () => setState(() => _askReason = false),
          child: const Text('Back'),
        ),
        FilledButton(
          onPressed: _saving || !valid
              ? null
              : () => _save(AppConstants.statusNotVisited, reason: text),
          style: FilledButton.styleFrom(
            backgroundColor: AttendanceColors.notVisited,
          ),
          child: Text(_saving ? 'Saving…' : 'Save not visited'),
        ),
      ],
    );
  }
}
