/// Port of web `ScheduleGrid` overlap paging (schedule-grid.js): a room that
/// allows overlapping classes (the campus GYM, FIELD, SEAIT) is shown as
/// several weekly grids, "GYM 1", "GYM 2", …, so no two classes on one page
/// share a time.
library;

final RegExp _sharedVenue = RegExp(r'^(GYM|FIELD|SEAIT)\d*$', caseSensitive: false);

bool roomAllowsOverlap(Map<String, dynamic>? room) {
  if (room == null) return false;
  final flag = room['allowOverlap'];
  if (flag == true || flag == 1 || flag == '1') return true;
  if (flag == false || flag == 0 || flag == '0') return false;
  for (final key in ['building', 'name', 'label']) {
    final compact = (room[key] ?? '').toString().replaceAll(RegExp(r'\s+'), '');
    if (_sharedVenue.hasMatch(compact)) return true;
  }
  return (room['building'] ?? '').toString().trim().toLowerCase() == 'campus';
}

/// "GYM" for the gym, otherwise the room name without a trailing number.
String overlapPageBaseName(Map<String, dynamic>? room) {
  final name = ((room?['name'] ?? room?['label']) ?? 'Room').toString().trim();
  final m = _sharedVenue.firstMatch(name.replaceAll(RegExp(r'\s+'), ''));
  if (m != null) return m.group(1)!.toUpperCase();
  final building = (room?['building'] ?? '').toString().replaceAll(RegExp(r'\s+'), '');
  final b = _sharedVenue.firstMatch(building);
  if (b != null) return b.group(1)!.toUpperCase();
  final trimmed = name.replaceAll(RegExp(r'\s+\d+$'), '');
  return trimmed.isEmpty ? 'Room' : trimmed;
}

String overlapPageLabel(Map<String, dynamic>? room, int index) =>
    '${overlapPageBaseName(room)} ${index + 1}';

const _days = ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT', 'SUN'];

int _dayIndex(dynamic day) {
  final key = (day ?? '').toString().trim().toUpperCase();
  final short = key.length >= 3 ? key.substring(0, 3) : key;
  final i = _days.indexOf(short);
  return i < 0 ? 99 : i;
}

int? _minutes(dynamic value) {
  final m = RegExp(r'^(\d{1,2}):(\d{2})').firstMatch((value ?? '').toString().trim());
  if (m == null) return null;
  return int.parse(m.group(1)!) * 60 + int.parse(m.group(2)!);
}

bool _overlap(Map<String, dynamic> a, Map<String, dynamic> b) {
  if (_dayIndex(a['day']) != _dayIndex(b['day'])) return false;
  final as = _minutes(a['startTime']), ae = _minutes(a['endTime']);
  final bs = _minutes(b['startTime']), be = _minutes(b['endTime']);
  if (as == null || ae == null || bs == null || be == null) return false;
  return as < be && bs < ae;
}

/// Each meeting goes on the first page where it clashes with nothing.
List<List<Map<String, dynamic>>> partitionMeetingsIntoPages(
  List<Map<String, dynamic>> rows,
) {
  final sorted = [...rows]
    ..sort((a, b) {
      final d = _dayIndex(a['day']) - _dayIndex(b['day']);
      if (d != 0) return d;
      return (_minutes(a['startTime']) ?? 0) - (_minutes(b['startTime']) ?? 0);
    });
  final pages = <List<Map<String, dynamic>>>[];
  for (final row in sorted) {
    var placed = false;
    for (final page in pages) {
      if (!page.any((existing) => _overlap(existing, row))) {
        page.add(row);
        placed = true;
        break;
      }
    }
    if (!placed) pages.add([row]);
  }
  return pages.isEmpty ? [<Map<String, dynamic>>[]] : pages;
}
