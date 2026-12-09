import 'package:flutter/material.dart';

/// Attendance colors shared by Reports and the Weekly schedule, matching the
/// web badges (Present green, Late amber, Absent red, Early out purple,
/// Missing time out slate, Not visited blue, Excused teal, On leave rose).
class AttendanceColors {
  AttendanceColors._();

  static const present = Color(0xFF067647);
  static const late = Color(0xFFB45309);
  static const absent = Color(0xFFB42318);
  static const earlyOut = Color(0xFF6D28D9);
  static const missingOut = Color(0xFF475569);
  static const notVisited = Color(0xFF0369A1);
  static const excused = Color(0xFF0F766E);
  static const onLeave = Color(0xFF9D174D);

  /// Keys used across the app: Present, Late, Absent, EarlyOut, MissingOut.
  static Color? of(String? key) => switch (key) {
        'Present' => present,
        'Late' => late,
        'Absent' => absent,
        'EarlyOut' => earlyOut,
        'MissingOut' => missingOut,
        'NotVisited' => notVisited,
        'Excused' => excused,
        'OnLeave' => onLeave,
        _ => null,
      };

  static String label(String key) => switch (key) {
        'EarlyOut' => 'Early out',
        'MissingOut' => 'Missing time out',
        'NotVisited' => 'Not visited',
        'OnLeave' => 'On leave',
        'WrongRoom' => 'Wrong room',
        'NoSchedule' => 'No schedule',
        _ => key,
      };

  /// One color for a class from its time in and time out:
  /// Absent, then Early out, then Late, then Missing time out, then Present.
  static String? summaryKey({
    String? inStatus,
    String? outStatus,
    bool missingTimeOut = false,
  }) {
    // HR decisions win: on leave or excused for a valid reason.
    if (inStatus == 'OnLeave') return 'OnLeave';
    if (inStatus == 'Excused') return 'Excused';
    if (inStatus == 'Absent') return 'Absent';
    if (inStatus == 'NotVisited') return 'NotVisited';
    if (outStatus == 'EarlyOut') return 'EarlyOut';
    if (inStatus == 'Late') return 'Late';
    if (missingTimeOut) return 'MissingOut';
    if (inStatus == 'Present' || outStatus == 'Present') return 'Present';
    return null;
  }

  static const legendKeys = [
    'Present',
    'Late',
    'Absent',
    'EarlyOut',
    'MissingOut',
    'NotVisited',
    'Excused',
    'OnLeave',
  ];
}

/// A small colored status pill.
class AttendanceChip extends StatelessWidget {
  const AttendanceChip(this.statusKey, {super.key, this.dense = false});

  final String statusKey;
  final bool dense;

  @override
  Widget build(BuildContext context) {
    final color = AttendanceColors.of(statusKey) ??
        Theme.of(context).colorScheme.onSurfaceVariant;
    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: dense ? 6 : 8,
        vertical: dense ? 1 : 3,
      ),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.13),
        borderRadius: BorderRadius.circular(999),
        border: statusKey == 'MissingOut'
            ? Border.all(color: color.withValues(alpha: 0.6))
            : null,
      ),
      child: Text(
        AttendanceColors.label(statusKey),
        style: TextStyle(
          color: color,
          fontSize: dense ? 10.5 : 12,
          fontWeight: FontWeight.w700,
        ),
      ),
    );
  }
}

/// Legend: what each attendance color means.
class AttendanceLegend extends StatelessWidget {
  const AttendanceLegend({super.key, this.showNotScanned = false});

  /// Adds the plain schedule color for classes with no scan yet (weekly grid).
  final bool showNotScanned;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    Widget item(Color color, String text, {bool dashed = false}) => Row(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 12,
              height: 12,
              decoration: BoxDecoration(
                color: dashed ? color.withValues(alpha: 0.25) : color,
                borderRadius: BorderRadius.circular(3),
                border: dashed ? Border.all(color: color) : null,
              ),
            ),
            const SizedBox(width: 5),
            Text(text, style: theme.textTheme.bodySmall),
          ],
        );
    return Wrap(
      spacing: 12,
      runSpacing: 6,
      children: [
        for (final key in AttendanceColors.legendKeys)
          item(
            AttendanceColors.of(key)!,
            AttendanceColors.label(key),
            dashed: key == 'MissingOut',
          ),
        if (showNotScanned)
          item(
            theme.colorScheme.primary.withValues(alpha: 0.35),
            'No scan yet',
          ),
      ],
    );
  }
}
