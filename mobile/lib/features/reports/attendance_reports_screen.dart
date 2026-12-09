import 'package:flutter/material.dart';
import 'package:intl/intl.dart';

import '../../app_scope.dart';
import '../../core/attendance_colors.dart';
import '../../core/result.dart';
import '../../data/remote/reports_api.dart';

/// Attendance analytical reports (web analytics / oversight / review / mine).
class AttendanceReportsScreen extends StatefulWidget {
  const AttendanceReportsScreen({
    super.key,
    this.embeddedInShell = false,
  });

  final bool embeddedInShell;

  @override
  State<AttendanceReportsScreen> createState() =>
      _AttendanceReportsScreenState();
}

class _AttendanceReportsScreenState extends State<AttendanceReportsScreen>
    with SingleTickerProviderStateMixin {
  TabController? _tabs;
  ReportsApi? _api;
  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _topAbsent = [];
  List<Map<String, dynamic>> _records = [];
  bool _facultyOnly = false;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_api != null) return;
    final scope = AppScope.of(context);
    _api = ReportsApi(scope.http);
    final user = scope.authRepository.currentUser;
    _facultyOnly = user?.isFaculty == true;
    if (!_facultyOnly) {
      _tabs = TabController(length: 2, vsync: this);
    }
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  @override
  void dispose() {
    _tabs?.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final user = AppScope.of(context).authRepository.currentUser;
    final api = _api;
    if (user == null || api == null) return;
    setState(() {
      _loading = true;
      _error = null;
    });

    try {
      if (user.isFaculty) {
        final mine = await api.fetchMine();
        if (mine is Failure) {
          setState(() {
            _loading = false;
            _error = (mine as Failure).message;
          });
          return;
        }
        final data = (mine as Success<Map<String, dynamic>>).data;
        _records = _asMapList(data['records']);
        _topAbsent = [];
      } else {
        final top = await api.fetchTopAbsent();
        if (top is Success<Map<String, dynamic>>) {
          _topAbsent = _asMapList(top.data['topAbsent']);
        } else {
          _error = (top as Failure).message;
        }

        final Result<Map<String, dynamic>> list = user.isHr
            ? await api.fetchReview()
            : await api.fetchOversight();
        if (list is Success<Map<String, dynamic>>) {
          _records = _asMapList(list.data['records']);
        } else if (_error == null) {
          _error = (list as Failure).message;
        }
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  List<Map<String, dynamic>> _asMapList(dynamic raw) {
    if (raw is! List) return [];
    return raw
        .whereType<Map>()
        .map((e) => Map<String, dynamic>.from(e))
        .toList();
  }

  Widget _content() {
    if (_loading) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_error != null && _topAbsent.isEmpty && _records.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Text(_error!, textAlign: TextAlign.center),
        ),
      );
    }
    if (_facultyOnly) {
      return _RecordsList(records: _records);
    }
    final tabs = _tabs!;
    return Column(
      children: [
        Material(
          color: Theme.of(context).colorScheme.surface,
          child: TabBar(
            controller: tabs,
            tabs: const [
              Tab(text: 'Top absences'),
              Tab(text: 'Records'),
            ],
          ),
        ),
        Expanded(
          child: TabBarView(
            controller: tabs,
            children: [
              RefreshIndicator(
                onRefresh: _load,
                child: _topAbsent.isEmpty
                    ? ListView(
                        children: const [
                          SizedBox(height: 80),
                          Center(child: Text('No absence rankings.')),
                        ],
                      )
                    : ListView.separated(
                        padding: const EdgeInsets.all(16),
                        itemCount: _topAbsent.length,
                        separatorBuilder: (_, __) => const Divider(height: 1),
                        itemBuilder: (context, i) {
                          final row = _topAbsent[i];
                          final faculty = (row['faculty'] as Map?) ?? {};
                          final name = (faculty['fullName'] ??
                                  faculty['name'] ??
                                  'Faculty')
                              .toString();
                          final rank = row['rank'] ?? (i + 1);
                          final absentH =
                              row['absentHours'] ?? row['absentMinutes'];
                          final lateH =
                              row['lateHours'] ?? row['lateMinutes'];
                          final earlyH = row['earlyOutHours'] ?? 0;
                          return ListTile(
                            leading: CircleAvatar(child: Text('$rank')),
                            title: Text(name),
                            subtitle: Text(
                              'Absent: $absentH h · Late: $lateH h · '
                              'Early out: $earlyH h',
                            ),
                          );
                        },
                      ),
              ),
              RefreshIndicator(
                onRefresh: _load,
                child: _RecordsList(records: _records),
              ),
            ],
          ),
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    if (widget.embeddedInShell) {
      return _content();
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Attendance reports')),
      body: _content(),
    );
  }
}

class _RecordsList extends StatelessWidget {
  const _RecordsList({required this.records});
  final List<Map<String, dynamic>> records;

  static String _clock(dynamic value) {
    final raw = (value ?? '').toString();
    if (raw.isEmpty) return '—';
    final t = DateTime.tryParse(raw.replaceFirst(' ', 'T'));
    return t == null ? raw : DateFormat.jm().format(t);
  }

  static String _day(Map<String, dynamic> r) {
    final raw = (r['timeIn'] ?? r['timeOut'] ?? r['timestamp'] ?? '').toString();
    final t = DateTime.tryParse(raw.replaceFirst(' ', 'T'));
    return t == null ? '' : DateFormat.yMMMEd().format(t);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return ListView.separated(
      padding: const EdgeInsets.all(12),
      itemCount: records.length + 1,
      separatorBuilder: (_, i) =>
          i == 0 ? const SizedBox(height: 4) : const Divider(height: 1),
      itemBuilder: (context, i) {
        if (i == 0) {
          return Padding(
            padding: const EdgeInsets.fromLTRB(4, 0, 4, 8),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const AttendanceLegend(),
                if (records.isEmpty) ...[
                  const SizedBox(height: 60),
                  const Center(child: Text('No attendance records.')),
                ],
              ],
            ),
          );
        }
        final r = records[i - 1];
        final status = (r['status'] ?? '').toString();
        final hasIn = r.containsKey('timeIn') ? r['timeIn'] != null : true;
        final outStatus = r['outStatus']?.toString();
        final missing = r['missingTimeOut'] == true;
        final auto = r['autoAbsent'] == true;
        final remarks = (r['remarks'] ?? '').toString().trim();
        final onLeave = r['onLeave'] != null;
        final review = r['review'] as Map?;
        final edit = r['edit'] as Map?;
        final was = edit?['originalStatus']?.toString();
        // Absent / Not visited are marks, not arrivals: no time in to show.
        final noShow = status == 'Absent' ||
            status == 'NotVisited' ||
            (status == 'Excused' && (was == 'Absent' || was == 'NotVisited'));
        // HR's word on this record, if any.
        String? hrLine;
        if (onLeave) {
          hrLine = '${r['onLeaveLabel'] ?? 'On leave'} (added by HR)';
        } else if (status == 'Excused' && edit != null) {
          hrLine = 'Excused by ${edit['by'] ?? 'HR'}'
              '${was != null && was.isNotEmpty ? ' · was ${AttendanceColors.label(was)}' : ''}'
              '${edit['reason'] != null ? ': ${edit['reason']}' : ''}';
        } else if (review != null) {
          final rs = review['status']?.toString();
          hrLine = rs == 'Pending'
              ? 'Waiting for HR review'
              : rs == 'Approved'
                  ? 'Approved by ${review['by'] ?? 'HR'}'
                  : 'Declined by ${review['by'] ?? 'HR'} · was Not visited';
          if (review['note'] != null) hrLine = '$hrLine: ${review['note']}';
        }
        final faculty = (r['faculty'] as Map?) ?? {};
        final schedule = (r['schedule'] as Map?) ?? {};
        final counted = (r['counted'] as Map?) ?? {};
        final subject = (schedule['subjectCode'] ??
                schedule['subjectName'] ??
                schedule['expectedLabel'] ??
                '')
            .toString();
        final name = (faculty['fullName'] ?? faculty['name'] ?? '').toString();
        final earlyMin = (counted['earlyOutMinutes'] as num?)?.toInt() ?? 0;
        final lateMin = (counted['lateMinutes'] as num?)?.toInt() ?? 0;
        final classTime =
            '${schedule['startTime'] ?? ''}–${schedule['endTime'] ?? ''}';
        return Padding(
          padding: const EdgeInsets.symmetric(vertical: 10, horizontal: 4),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                [if (name.isNotEmpty) name, if (subject.isNotEmpty) subject]
                    .join(' · '),
                style: theme.textTheme.titleSmall,
              ),
              const SizedBox(height: 4),
              Wrap(
                spacing: 6,
                runSpacing: 4,
                children: [
                  if (hasIn)
                    AttendanceChip(onLeave ? 'OnLeave' : status, dense: true),
                  if (outStatus == 'EarlyOut')
                    const AttendanceChip('EarlyOut', dense: true),
                  if (missing) const AttendanceChip('MissingOut', dense: true),
                  if (auto)
                    Text(
                      'Auto · scanned in a later class',
                      style: theme.textTheme.labelSmall,
                    ),
                ],
              ),
              const SizedBox(height: 4),
              Text(
                '${_day(r)} · class $classTime\n'
                'In ${hasIn && !auto && !noShow ? _clock(r['timeIn'] ?? r['timestamp']) : '—'} · '
                'Out ${_clock(r['timeOut'])}'
                '${lateMin > 0 ? ' · $lateMin min late' : ''}'
                '${earlyMin > 0 ? ' · $earlyMin min early out' : ''}',
                style: theme.textTheme.bodySmall,
              ),
              if (hrLine != null) ...[
                const SizedBox(height: 2),
                Text(
                  hrLine,
                  style: theme.textTheme.bodySmall?.copyWith(
                    fontWeight: FontWeight.w600,
                  ),
                ),
              ],
              if (remarks.isNotEmpty) ...[
                const SizedBox(height: 2),
                Text(
                  'Reason: $remarks',
                  style: theme.textTheme.bodySmall?.copyWith(
                    fontStyle: FontStyle.italic,
                  ),
                ),
              ],
            ],
          ),
        );
      },
    );
  }
}
