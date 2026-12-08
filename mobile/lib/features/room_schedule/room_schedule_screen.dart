import 'package:flutter/material.dart';

import '../../app_scope.dart';
import '../../core/result.dart';
import '../../data/remote/schedule_api.dart';
import '../schedule/mark_class_dialog.dart';
import '../schedule/overlap_pages.dart';
import '../schedule/schedule_detail_view.dart';
import '../schedule/schedule_pick_card.dart';

/// Port of web faculty timetable: room/faculty cards, then weekly grid.
class RoomScheduleScreen extends StatefulWidget {
  const RoomScheduleScreen({
    super.key,
    this.embeddedInShell = false,
  });

  final bool embeddedInShell;

  @override
  State<RoomScheduleScreen> createState() => _RoomScheduleScreenState();
}

enum _BrowseMode { room, faculty }

class _RoomScheduleScreenState extends State<RoomScheduleScreen> {
  ScheduleApi? _api;
  List<Map<String, dynamic>> _rooms = [];
  List<Map<String, dynamic>> _faculty = [];
  List<Map<String, dynamic>> _meetings = [];
  _BrowseMode _mode = _BrowseMode.room;
  String? _detailKind;
  String? _detailId;
  String _facultyQuery = '';
  List<Map<String, dynamic>> _departments = [];
  /// This week's attendance color per schedule uid (empty if it can't load).
  Map<String, String> _attendance = const {};

  /// Marks saved on this phone from the grid (shown before they sync).
  final Map<String, String> _marked = {};
  /// Selected department uid; '' is every department.
  String _deptFilter = '';
  bool _loading = true;
  String? _error;

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_api != null) return;
    _api = ScheduleApi(AppScope.of(context).http);
    WidgetsBinding.instance.addPostFrameCallback((_) => _load());
  }

  Future<void> _load() async {
    final api = _api;
    if (api == null) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    final roomsRes = await api.listRooms();
    final schedRes = await api.listFacultySchedules();
    final facultyRes = await api.listFaculty();
    final deptRes = await api.listDepartments();
    final weekRes = await api.fetchWeekAttendance();
    if (!mounted) return;
    if (roomsRes is Failure<List<Map<String, dynamic>>>) {
      setState(() {
        _loading = false;
        _error = roomsRes.message;
      });
      return;
    }
    if (schedRes is Failure<List<Map<String, dynamic>>>) {
      setState(() {
        _loading = false;
        _error = schedRes.message;
      });
      return;
    }
    setState(() {
      _rooms = (roomsRes as Success<List<Map<String, dynamic>>>).data;
      _meetings = (schedRes as Success<List<Map<String, dynamic>>>).data;
      _faculty = facultyRes is Success<List<Map<String, dynamic>>>
          ? facultyRes.data
          : const [];
      _departments = deptRes is Success<List<Map<String, dynamic>>>
          ? deptRes.data
          : const [];
      _attendance = weekRes is Success<Map<String, String>>
          ? weekRes.data
          : const {};
      _loading = false;
    });
  }

  Future<void> _onTapMeetings(List<Map<String, dynamic>> meetings) async {
    final saved = await showMarkClassDialog(
      context,
      meetings: meetings,
      attendance: {..._attendance, ..._marked},
    );
    if (saved == null || !mounted) return;
    setState(() => _marked[saved.key] = saved.value);
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          'Saved: ${saved.value == 'Absent' ? 'Absent' : 'Not visited'} · pending sync',
        ),
      ),
    );
  }

  String _roomLabel(Map<String, dynamic> r) {
    // "Campus / GYM" reads as just "GYM", like the web.
    final label = (r['label'] ?? '')
        .toString()
        .trim()
        .replaceFirst(RegExp(r'^Campus\s*/\s*', caseSensitive: false), '');
    if (label.isNotEmpty) return label;
    final b = (r['building'] ?? '').toString();
    final n = (r['name'] ?? '').toString();
    if (b.isEmpty) return n;
    if (n.isEmpty) return b;
    return '$b / $n';
  }

  String _roomType(Map<String, dynamic> r) {
    return (r['roomType'] ?? r['room_type'] ?? 'LECTURE').toString().toUpperCase();
  }

  List<Map<String, dynamic>> _meetingsForRoom(String roomId) {
    return _meetings
        .where((row) => (row['roomId'] ?? '').toString() == roomId)
        .toList();
  }

  List<Map<String, dynamic>> _meetingsForFaculty(String facultyId) {
    return _meetings
        .where((row) => (row['facultyId'] ?? '').toString() == facultyId)
        .toList();
  }

  String _instructor(Map<String, dynamic> row) {
    final name =
        (row['instructor'] ?? row['facultyName'] ?? '').toString().trim();
    return name.isEmpty ? 'TBF' : name;
  }

  String _facultyName(String id, List<Map<String, dynamic>> rows) {
    for (final f in _faculty) {
      if ((f['uid'] ?? '').toString() == id) {
        final name = (f['fullName'] ?? '').toString().trim();
        if (name.isNotEmpty) return name;
        final combined =
            '${f['firstName'] ?? ''} ${f['lastName'] ?? ''}'.trim();
        if (combined.isNotEmpty) return combined;
      }
    }
    if (rows.isNotEmpty) return _instructor(rows.first);
    return 'Faculty';
  }

  String _facultyDept(String id) {
    for (final f in _faculty) {
      if ((f['uid'] ?? '').toString() == id) {
        return (f['departmentId'] ?? '').toString();
      }
    }
    return '';
  }

  String _deptName(String uid) {
    for (final d in _departments) {
      if ((d['uid'] ?? '').toString() == uid) {
        return (d['name'] ?? '').toString();
      }
    }
    return '';
  }

  /// Departments that have at least one faculty member, by name.
  List<Map<String, dynamic>> _deptOptions() {
    final used = _faculty
        .map((f) => (f['departmentId'] ?? '').toString())
        .where((d) => d.isNotEmpty)
        .toSet();
    return _departments
        .where((d) => used.contains((d['uid'] ?? '').toString()))
        .toList();
  }

  String _employmentLabel(String id) {
    for (final f in _faculty) {
      if ((f['uid'] ?? '').toString() == id) {
        final raw = (f['employmentType'] ?? '').toString();
        if (raw == 'PartTime') return 'Part-time';
        if (raw == 'Regular') return 'Regular';
      }
    }
    return '';
  }

  Widget _cards() {
    if (_mode == _BrowseMode.room) {
      final groups = <String, List<Map<String, dynamic>>>{
        'SHARED': [],
        'LECTURE': [],
        'LAB': [],
        'OTHER': [],
      };
      for (final room in _rooms) {
        final type = _roomType(room);
        if (roomAllowsOverlap(room)) {
          groups['SHARED']!.add(room);
        } else if (type == 'LAB') {
          groups['LAB']!.add(room);
        } else if (type == 'LECTURE') {
          groups['LECTURE']!.add(room);
        } else {
          groups['OTHER']!.add(room);
        }
      }
      const order = ['SHARED', 'LECTURE', 'LAB', 'OTHER'];
      const labels = {
        'SHARED': 'Campus gym and shared venues',
        'LECTURE': 'Lecture rooms',
        'LAB': 'Lab rooms',
        'OTHER': 'Other rooms',
      };
      final sections = <GroupedScheduleSection>[];
      for (final key in order) {
        final rooms = groups[key]!;
        if (rooms.isEmpty) continue;
        sections.add(
          GroupedScheduleSection(
            label: labels[key]!,
            children: rooms.map((room) {
              final id = (room['uid'] ?? '').toString();
              final rows = _meetingsForRoom(id);
              final type = _roomType(room);
              final free = rows.isEmpty ? ' · free' : '';
              final shared = roomAllowsOverlap(room);
              final pageCount =
                  shared ? partitionMeetingsIntoPages(rows).length : 1;
              final meetings =
                  '${rows.length} meeting${rows.length == 1 ? '' : 's'}';
              return SchedulePickCard(
                eyebrow: shared ? 'Shared venue$free' : '$type$free',
                title: _roomLabel(room),
                stat: pageCount > 1 ? '${rows.length} mtgs · $pageCount pages' : meetings,
                onTap: () => setState(() {
                  _detailKind = 'room';
                  _detailId = id;
                }),
              );
            }).toList(),
          ),
        );
      }
      return GroupedScheduleCardList(
        sections: sections,
        emptyLabel: 'No rooms to browse.',
      );
    }

    final byFaculty = <String, List<Map<String, dynamic>>>{};
    for (final row in _meetings) {
      final id = (row['facultyId'] ?? '').toString().trim();
      if (id.isEmpty) continue;
      byFaculty.putIfAbsent(id, () => []).add(row);
    }
    for (final f in _faculty) {
      final id = (f['uid'] ?? '').toString().trim();
      if (id.isEmpty) continue;
      byFaculty.putIfAbsent(id, () => []);
    }
    final q = _facultyQuery.trim().toLowerCase();
    final ids = byFaculty.keys.toList()
      ..sort((a, b) =>
          _facultyName(a, byFaculty[a]!).compareTo(_facultyName(b, byFaculty[b]!)));
    final cards = ids.where((id) {
      if (_deptFilter.isNotEmpty && _facultyDept(id) != _deptFilter) {
        return false;
      }
      if (q.isEmpty) return true;
      return _facultyName(id, byFaculty[id]!).toLowerCase().contains(q);
    }).map((id) {
      final rows = byFaculty[id]!;
      final emp = _employmentLabel(id);
      final dept = _deptFilter.isEmpty ? _deptName(_facultyDept(id)) : '';
      final kind = emp.isEmpty ? 'Faculty' : emp;
      final eyebrow = rows.isEmpty
          ? 'No meetings this term'
          : (dept.isEmpty ? kind : '$dept · $kind');
      return SchedulePickCard(
        eyebrow: eyebrow,
        title: _facultyName(id, rows),
        stat: rows.isEmpty
            ? 'Available · load 0'
            : '${rows.length} meeting${rows.length == 1 ? '' : 's'}',
        onTap: () => setState(() {
          _detailKind = 'faculty';
          _detailId = id;
        }),
      );
    }).toList();
    return GroupedScheduleCardList(
      emptyLabel: _deptFilter.isEmpty
          ? 'No faculty to browse.'
          : 'No faculty in ${_deptName(_deptFilter)}.',
      sections: [
        if (cards.isNotEmpty)
          GroupedScheduleSection(
            label: _deptFilter.isEmpty ? 'Faculty' : _deptName(_deptFilter),
            children: cards,
          ),
      ],
    );
  }

  Widget _content() {
    if (_loading) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_error != null && _meetings.isEmpty && _rooms.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(_error!, textAlign: TextAlign.center),
              const SizedBox(height: 12),
              FilledButton(onPressed: _load, child: const Text('Retry')),
            ],
          ),
        ),
      );
    }

    if (_detailKind != null && _detailId != null) {
      final rows = _detailKind == 'room'
          ? _meetingsForRoom(_detailId!)
          : _meetingsForFaculty(_detailId!);
      String title = 'Weekly grid';
      if (_detailKind == 'room') {
        Map<String, dynamic>? room;
        for (final r in _rooms) {
          if ((r['uid'] ?? '').toString() == _detailId) {
            room = r;
            break;
          }
        }
        title = room == null ? 'Room' : _roomLabel(room);
      } else {
        title = _facultyName(_detailId!, rows);
      }
      Map<String, dynamic>? pagedRoom;
      if (_detailKind == 'room') {
        for (final r in _rooms) {
          if ((r['uid'] ?? '').toString() == _detailId) pagedRoom = r;
        }
      }
      return ScheduleDetailView(
        pagedRoom: pagedRoom,
        attendance: {..._attendance, ..._marked},
        onTapMeetings: AppScope.of(context).authRepository.currentUser?.isChecker == true
            ? _onTapMeetings
            : null,
        title: title,
        subtitle: '${rows.length} meeting${rows.length == 1 ? '' : 's'}',
        meetings: rows,
        onBack: () => setState(() {
          _detailKind = null;
          _detailId = null;
        }),
      );
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
          child: SegmentedButton<_BrowseMode>(
            segments: const [
              ButtonSegment(
                value: _BrowseMode.room,
                label: Text('By room'),
                icon: Icon(Icons.meeting_room_outlined),
              ),
              ButtonSegment(
                value: _BrowseMode.faculty,
                label: Text('By faculty'),
                icon: Icon(Icons.person_outline),
              ),
            ],
            selected: {_mode},
            onSelectionChanged: (next) {
              setState(() => _mode = next.first);
            },
          ),
        ),
        if (_mode == _BrowseMode.faculty)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: TextField(
              decoration: const InputDecoration(
                hintText: 'Filter faculty…',
                prefixIcon: Icon(Icons.search),
                border: OutlineInputBorder(),
                isDense: true,
              ),
              onChanged: (value) => setState(() => _facultyQuery = value),
            ),
          ),
        if (_mode == _BrowseMode.faculty && _deptOptions().length > 1)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
            child: DropdownButtonFormField<String>(
              initialValue: _deptFilter,
              isExpanded: true,
              decoration: const InputDecoration(
                labelText: 'Department',
                prefixIcon: Icon(Icons.apartment_outlined),
                border: OutlineInputBorder(),
                isDense: true,
              ),
              items: [
                const DropdownMenuItem(
                  value: '',
                  child: Text('All departments'),
                ),
                for (final d in _deptOptions())
                  DropdownMenuItem(
                    value: (d['uid'] ?? '').toString(),
                    child: Text(
                      (d['name'] ?? '').toString(),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
              ],
              onChanged: (value) => setState(() => _deptFilter = value ?? ''),
            ),
          ),
        if (_error != null)
          Padding(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
            child: Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ),
        Expanded(child: _cards()),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    if (widget.embeddedInShell) {
      return _content();
    }
    return Scaffold(
      appBar: AppBar(title: const Text('Weekly schedule')),
      body: _content(),
    );
  }
}
