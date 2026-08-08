import 'dart:async';
import 'package:flutter/material.dart';
import 'package:provider/provider.dart';
import 'package:google_fonts/google_fonts.dart';
import '../providers/auth_provider.dart';
import '../theme/myolix_colors.dart';

class SplashScreen extends StatefulWidget {
  const SplashScreen({super.key});
  @override
  State<SplashScreen> createState() => _SplashScreenState();
}

class _SplashScreenState extends State<SplashScreen>
    with SingleTickerProviderStateMixin {
  static const _totalDuration = Duration(milliseconds: 3000);
  static const _title = 'MYOLIX';

  // ── Timeline (fractions of _totalDuration) ────────────────────────────────
  // 0.00 - 0.22  Dumbbell forges in (scale + rotate), sits still
  // 0.22 - 0.44  REVEAL: a growing circle, centered on the dumbbell,
  //              expands outward — the real app icon is clipped to that
  //              circle, so it looks like the icon is physically emerging
  //              FROM the dumbbell's center, expanding to fully cover it.
  // 0.44 - 1.00  Icon fully revealed and STATIC — nothing else touches its
  //              opacity/scale/clip for the rest of the timeline, so it
  //              cannot disappear during typing, subtitle, or spinner.
  // 0.46 - 0.78  Title types out, letter by letter
  // 0.80 - 0.90  Subtitle fades in
  // 0.90 - 1.00  Loading spinner fades in
  static const _revealStart = 0.22;
  static const _revealEnd   = 0.44;

  late final AnimationController _controller;

  late final Animation<double> _dumbbellScale;
  late final Animation<double> _dumbbellRotation;

  // Drives the expanding-circle reveal of the real icon (0 = fully hidden
  // behind the dumbbell, 1 = fully revealed / covers the whole icon area)
  late final Animation<double> _revealProgress;

  late final Animation<double> _titleProgress;
  late final Animation<double> _subtitleOpacity;
  late final Animation<double> _spinnerOpacity;

  bool _logoAssetMissing = false;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(vsync: this, duration: _totalDuration);

    _dumbbellScale = Tween<double>(begin: 0.3, end: 1.0).animate(
      CurvedAnimation(
        parent: _controller,
        curve: const Interval(0.0, _revealStart, curve: Curves.easeOutBack),
      ),
    );
    _dumbbellRotation = Tween<double>(begin: -0.4, end: 0.0).animate(
      CurvedAnimation(
        parent: _controller,
        curve: const Interval(0.0, _revealStart, curve: Curves.easeOutBack),
      ),
    );

    _revealProgress = Tween<double>(begin: 0.0, end: 1.0).animate(
      CurvedAnimation(
        parent: _controller,
        curve: const Interval(_revealStart, _revealEnd, curve: Curves.easeInOutCubic),
      ),
    );

    _titleProgress = Tween<double>(begin: 0, end: _title.length.toDouble())
        .animate(CurvedAnimation(
      parent: _controller,
      curve: const Interval(0.46, 0.78, curve: Curves.easeIn),
    ));

    _subtitleOpacity = Tween<double>(begin: 0.0, end: 1.0).animate(
      CurvedAnimation(
        parent: _controller,
        curve: const Interval(0.80, 0.90, curve: Curves.easeIn),
      ),
    );
    _spinnerOpacity = Tween<double>(begin: 0.0, end: 1.0).animate(
      CurvedAnimation(
        parent: _controller,
        curve: const Interval(0.90, 1.0, curve: Curves.easeIn),
      ),
    );

    _controller.forward();
    Timer(_totalDuration + const Duration(milliseconds: 200), _route);
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  void _route() {
    if (!mounted) return;
    final auth = context.read<AuthProvider>();
    if (!auth.isLoggedIn) {
      Navigator.pushReplacementNamed(context, '/login');
    } else if (!auth.hasProfile) {
      Navigator.pushReplacementNamed(context, '/onboarding');
    } else {
      Navigator.pushReplacementNamed(context, '/home');
    }
  }

  String _visibleTitle() {
    final count = _titleProgress.value.floor().clamp(0, _title.length);
    return _title.substring(0, count);
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: MyolixColors.bg,
      body: Center(
        child: AnimatedBuilder(
          animation: _controller,
          builder: (context, _) {
            return Column(
              mainAxisAlignment: MainAxisAlignment.center,
              crossAxisAlignment: CrossAxisAlignment.center,
              children: [
                SizedBox(
                  width: 150,
                  height: 150,
                  child: Stack(
                    alignment: Alignment.center,
                    children: [
                      // Dumbbell — forges in and then just sits still,
                      // acting as the "seed" the icon emerges from. It's
                      // gradually covered by the expanding icon on top,
                      // never separately animated away.
                      Transform.rotate(
                        angle: _dumbbellRotation.value,
                        child: Transform.scale(
                          scale: _dumbbellScale.value,
                          child: _dumbbellIcon(),
                        ),
                      ),

                      // Real app icon — clipped to a circle that grows
                      // from the dumbbell's center outward, so the icon
                      // visibly emerges FROM the dumbbell rather than
                      // simply fading in over it.
                      if (!_logoAssetMissing)
                        ClipPath(
                          clipper: _CircleRevealClipper(_revealProgress.value),
                          child: Image.asset(
                            'assets/images/logo.png',
                            width: 150,
                            height: 150,
                            fit: BoxFit.contain,
                            errorBuilder: (context, error, stack) {
                              WidgetsBinding.instance
                                  .addPostFrameCallback((_) {
                                if (mounted) {
                                  setState(() => _logoAssetMissing = true);
                                }
                              });
                              return const SizedBox.shrink();
                            },
                          ),
                        ),
                    ],
                  ),
                ),

                const SizedBox(height: 28),

                SizedBox(
                  height: 48,
                  child: Center(
                    child: Text(
                      _visibleTitle(),
                      style: GoogleFonts.rajdhani(
                        fontSize: 40,
                        fontWeight: FontWeight.w800,
                        color: Colors.white,
                        letterSpacing: 6,
                      ),
                    ),
                  ),
                ),

                const SizedBox(height: 6),

                Opacity(
                  opacity: _subtitleOpacity.value,
                  child: Text(
                    'FORGE YOUR STRENGTH',
                    style: GoogleFonts.rajdhani(
                      fontSize: 13,
                      fontWeight: FontWeight.w600,
                      color: MyolixColors.primary,
                      letterSpacing: 3,
                    ),
                  ),
                ),

                const SizedBox(height: 44),

                Opacity(
                  opacity: _spinnerOpacity.value,
                  child: const SizedBox(
                    width: 28, height: 28,
                    child: CircularProgressIndicator(
                      color: MyolixColors.primary,
                      strokeWidth: 2.5,
                    ),
                  ),
                ),
              ],
            );
          },
        ),
      ),
    );
  }

  Widget _dumbbellIcon() {
    return Container(
      width: 140,
      height: 140,
      decoration: BoxDecoration(
        color: Colors.black,
        borderRadius: BorderRadius.circular(32),
        border: Border.all(
            color: MyolixColors.primary.withOpacity(0.5), width: 1.5),
        boxShadow: [
          BoxShadow(
            color: MyolixColors.primary.withOpacity(0.25),
            blurRadius: 30,
            spreadRadius: 2,
          ),
        ],
      ),
      child: Center(
        child: ShaderMask(
          shaderCallback: (bounds) => LinearGradient(
            colors: [MyolixColors.silver, MyolixColors.primary],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ).createShader(bounds),
          child: const Icon(Icons.fitness_center,
              size: 64, color: Colors.white),
        ),
      ),
    );
  }
}

/// Clips its child to a circle centered in the widget, whose radius grows
/// from 0 to fully-covering as [fraction] goes from 0 to 1. Used to make
/// the real app icon look like it's expanding outward from the dumbbell's
/// center — a literal "emerging from" reveal rather than a plain fade.
class _CircleRevealClipper extends CustomClipper<Path> {
  final double fraction;
  _CircleRevealClipper(this.fraction);

  @override
  Path getClip(Size size) {
    final center = Offset(size.width / 2, size.height / 2);
    // longestSide/2 * ~1.5 comfortably covers the full square even at
    // the corners once fraction reaches 1.0
    final maxRadius = size.longestSide * 0.8;
    return Path()
      ..addOval(Rect.fromCircle(center: center, radius: maxRadius * fraction));
  }

  @override
  bool shouldReclip(covariant _CircleRevealClipper oldClipper) =>
      oldClipper.fraction != fraction;
}