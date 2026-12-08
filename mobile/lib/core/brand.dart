import 'package:flutter/material.dart';

/// Logo files bundled in assets/logos (copied from public/img on the web).
class BrandAssets {
  BrandAssets._();
  static const scheduleGuard = 'assets/logos/scheduleguard.png';
  static const seait = 'assets/logos/seait.png';
  static const cict = 'assets/logos/cict.png';
}

/// A logo on a white disc, so it reads on the teal drawer header too.
class LogoBadge extends StatelessWidget {
  const LogoBadge(this.asset, {super.key, this.size = 44, this.label});

  final String asset;
  final double size;
  final String? label;

  @override
  Widget build(BuildContext context) {
    return Semantics(
      label: label,
      image: true,
      child: Container(
        width: size,
        height: size,
        padding: EdgeInsets.all(size * 0.1),
        decoration: const BoxDecoration(
          color: Colors.white,
          shape: BoxShape.circle,
        ),
        child: Image.asset(asset, fit: BoxFit.contain),
      ),
    );
  }
}

/// School and department logos side by side: SEAIT, then CICT.
class SchoolLogos extends StatelessWidget {
  const SchoolLogos({super.key, this.size = 40});

  final double size;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        LogoBadge(BrandAssets.seait, size: size, label: 'SEAIT'),
        const SizedBox(width: 8),
        LogoBadge(BrandAssets.cict, size: size, label: 'CICT'),
      ],
    );
  }
}
