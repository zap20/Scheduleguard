import 'package:flutter/material.dart';

import '../../core/attendance_colors.dart';
import '../room_schedule/weekly_schedule_grid.dart';
import 'overlap_pages.dart';

/// One weekly grid for a room, faculty member or block. A room that allows
/// overlapping classes (the campus gym) is split like the web: one page per
/// set of classes that don't clash, picked with GYM 1, GYM 2, … chips.
class ScheduleDetailView extends StatefulWidget {
  const ScheduleDetailView({
    super.key,
    required this.title,
    required this.subtitle,
    required this.meetings,
    required this.onBack,
    this.showBack = true,
    this.emptyLabel = 'No meetings for this selection.',
    this.pagedRoom,
    this.attendance,
    this.onTapMeetings,
  });

  final String title;
  final String subtitle;
  final List<Map<String, dynamic>> meetings;
  final VoidCallback onBack;
  final bool showBack;
  final String emptyLabel;

  /// The room being shown, when it may be split into overlap pages.
  final Map<String, dynamic>? pagedRoom;

  /// This week's attendance color per schedule uid. When given, classes are
  /// colored and a legend is shown.
  final Map<String, String>? attendance;

  /// Tap on a class cell (e.g. to mark it absent). Null = read-only grid.
  final void Function(List<Map<String, dynamic>> meetings)? onTapMeetings;

  @override
  State<ScheduleDetailView> createState() => _ScheduleDetailViewState();
}

class _ScheduleDetailViewState extends State<ScheduleDetailView> {
  int _page = 0;

  @override
  void didUpdateWidget(covariant ScheduleDetailView oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.title != widget.title) _page = 0;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final paged = widget.pagedRoom != null && roomAllowsOverlap(widget.pagedRoom);
    final pages = paged
        ? partitionMeetingsIntoPages(widget.meetings)
        : [widget.meetings];
    final usePages = pages.length > 1;
    if (_page >= pages.length) _page = 0;
    final visible = usePages ? pages[_page] : widget.meetings;
    final subtitle = usePages
        ? '${overlapPageLabel(widget.pagedRoom, _page)} of ${pages.length} · '
            '${visible.length} meeting${visible.length == 1 ? '' : 's'} on this page · '
            '${widget.meetings.length} total'
        : widget.subtitle;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.showBack)
          Padding(
            padding: const EdgeInsets.fromLTRB(8, 8, 16, 4),
            child: Row(
              children: [
                TextButton.icon(
                  onPressed: widget.onBack,
                  icon: const Icon(Icons.arrow_back),
                  label: const Text('Back to cards'),
                ),
              ],
            ),
          ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 0, 16, 8),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(widget.title, style: theme.textTheme.headlineSmall),
              const SizedBox(height: 4),
              Text(
                subtitle,
                style: theme.textTheme.bodyMedium?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
              if (widget.attendance != null) ...[
                const SizedBox(height: 8),
                Text(
                  widget.onTapMeetings == null
                      ? 'Colors show this week\'s attendance.'
                      : 'Colors show this week\'s attendance. Tap a class that '
                          'has started to mark it absent or not visited.',
                  style: theme.textTheme.bodySmall,
                ),
                const SizedBox(height: 4),
                const AttendanceLegend(showNotScanned: true),
              ],
            ],
          ),
        ),
        if (usePages)
          SizedBox(
            height: 48,
            child: ListView.separated(
              scrollDirection: Axis.horizontal,
              padding: const EdgeInsets.symmetric(horizontal: 16),
              itemCount: pages.length,
              separatorBuilder: (_, _) => const SizedBox(width: 8),
              itemBuilder: (context, i) => ChoiceChip(
                label: Text(
                  '${overlapPageLabel(widget.pagedRoom, i)} · ${pages[i].length}',
                ),
                selected: i == _page,
                onSelected: (_) => setState(() => _page = i),
              ),
            ),
          ),
        Expanded(
          child: widget.meetings.isEmpty
              ? Center(child: Text(widget.emptyLabel))
              : Padding(
                  padding: const EdgeInsets.fromLTRB(12, 4, 12, 12),
                  child: WeeklyScheduleGrid(
                    key: ValueKey('${widget.title}-$_page'),
                    blocks: ScheduleGridBlock.fromMeetings(
                      visible,
                      statusBySchedule: widget.attendance,
                    ),
                    onTapMeetings: widget.onTapMeetings,
                  ),
                ),
        ),
      ],
    );
  }
}
