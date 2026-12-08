import 'package:flutter/material.dart';

import '../../core/theme.dart';

/// Port of web `.schedule-pick-card` (faculty / student / room browsers).
class SchedulePickCard extends StatelessWidget {
  const SchedulePickCard({
    super.key,
    required this.eyebrow,
    required this.title,
    required this.stat,
    this.cta = 'View weekly grid →',
    required this.onTap,
  });

  final String eyebrow;
  final String title;
  final String stat;
  final String cta;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Material(
      color: theme.colorScheme.surface,
      borderRadius: BorderRadius.circular(14),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(14),
        child: Ink(
          decoration: BoxDecoration(
            borderRadius: BorderRadius.circular(14),
            border: Border.all(
              color: theme.colorScheme.outline.withValues(alpha: 0.28),
            ),
          ),
          padding: const EdgeInsets.fromLTRB(12, 10, 12, 10),
          // Same height for every card in a row: the title takes two lines
          // at most and the stat sits at the bottom.
          child: SizedBox(
            height: 104,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  eyebrow.toUpperCase(),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.labelSmall?.copyWith(
                    letterSpacing: 0.8,
                    fontWeight: FontWeight.w700,
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: 4),
                Text(
                  title,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                    height: 1.2,
                  ),
                ),
                const Spacer(),
                Row(
                  children: [
                    Expanded(
                      child: Text(
                        stat,
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ),
                    Icon(Icons.chevron_right, size: 18, color: AppTheme.brand),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class GroupedScheduleSection {
  const GroupedScheduleSection({required this.label, required this.children});
  final String label;
  final List<Widget> children;
}

class GroupedScheduleCardList extends StatelessWidget {
  const GroupedScheduleCardList({
    super.key,
    required this.sections,
    this.emptyLabel = 'Nothing to browse.',
  });

  final List<GroupedScheduleSection> sections;
  final String emptyLabel;

  @override
  Widget build(BuildContext context) {
    if (sections.isEmpty) {
      return Center(child: Text(emptyLabel));
    }
    return LayoutBuilder(
      builder: (context, constraints) {
        const gap = 10.0;
        const pad = 16.0;
        final inner = constraints.maxWidth - pad * 2;
        // Two equal columns on a phone, more on wider screens.
        final columns = inner >= 900 ? 4 : (inner >= 600 ? 3 : 2);
        final cardWidth = (inner - gap * (columns - 1)) / columns;
        return ListView.builder(
          padding: const EdgeInsets.fromLTRB(pad, 8, pad, 24),
          itemCount: sections.length,
          itemBuilder: (context, i) {
            final section = sections[i];
            final theme = Theme.of(context);
            return Padding(
              padding: const EdgeInsets.only(bottom: 18),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          section.label,
                          style: theme.textTheme.titleSmall?.copyWith(
                            fontWeight: FontWeight.w700,
                            letterSpacing: 0.3,
                          ),
                        ),
                      ),
                      Text(
                        '${section.children.length}',
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: gap,
                    runSpacing: gap,
                    children: section.children
                        .map((child) => SizedBox(width: cardWidth, child: child))
                        .toList(),
                  ),
                ],
              ),
            );
          },
        );
      },
    );
  }
}
