import 'package:flutter/material.dart';

/// Myolix brand palette — pulled directly from the app icon:
/// near-black background, a metallic silver "M" mark, and a
/// lime/olive green accent.
class MyolixColors {
  static const bg         = Color(0xFF0A0A0A); // near-black, matches icon backdrop
  static const surface    = Color(0xFF161616); // card/surface — slightly lifted black
  static const surfaceAlt = Color(0xFF1E1E1E); // secondary surface (inputs, chips)
  static const primary    = Color(0xFF8DC63F); // the icon's lime/olive green
  static const primaryDim = Color(0xFF6FA02F); // darker green for pressed/borders
  static const silver     = Color(0xFFC0C0C0); // metallic silver from the "M"
  static const silverDim  = Color(0xFF8A8A8A); // muted steel grey
  static const danger     = Color(0xFFFF6B6B); // urgent/today/deload accents
  static const textMuted  = Color(0xFF9A9A9A);
}