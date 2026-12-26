package com.agenthub.app;

import android.content.Context;
import android.graphics.*;
import android.graphics.drawable.Drawable;

/**
 * Pure native Android Canvas vector Drawables for Agent Hub v1.4.0.
 * Zero WebView, zero emoji fallback glitches, crisp on every screen density.
 */
public final class Icons {
    private Icons() {}

    private static float dp(Context ctx, float v) {
        return v * ctx.getResources().getDisplayMetrics().density;
    }

    private static Paint strokePaint(int color, float strokePx) {
        Paint p = new Paint(Paint.ANTI_ALIAS_FLAG);
        p.setStyle(Paint.Style.STROKE);
        p.setColor(color);
        p.setStrokeWidth(strokePx);
        p.setStrokeCap(Paint.Cap.ROUND);
        p.setStrokeJoin(Paint.Join.ROUND);
        return p;
    }

    private static Paint fillPaint(int color) {
        Paint p = new Paint(Paint.ANTI_ALIAS_FLAG);
        p.setStyle(Paint.Style.FILL);
        p.setColor(color);
        return p;
    }

    private static abstract class BaseDrawable extends Drawable {
        final int wPx, hPx;
        int alpha = 255;

        BaseDrawable(int wPx, int hPx) {
            this.wPx = wPx;
            this.hPx = hPx;
        }

        @Override public int getIntrinsicWidth() { return wPx; }
        @Override public int getIntrinsicHeight() { return hPx; }
        @Override public void setAlpha(int a) { this.alpha = a; invalidateSelf(); }
        @Override public void setColorFilter(ColorFilter cf) {}
        @Override public int getOpacity() { return PixelFormat.TRANSLUCENT; }
    }

    /** Bottom navigation icons matching locked mockups: Hub, Space, Media, Project, Discover, Settings. */
    public static Drawable nav(final Context ctx, final String name, final int color) {
        final int sz = Math.round(dp(ctx, 20));
        final float st = dp(ctx, 1.75f);
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                Paint p = strokePaint(color, st);
                float pad = w * 0.14f;
                if ("Hub".equals(name)) {
                    float box = (w - pad * 2 - w * 0.14f) / 2f;
                    float gap = w * 0.14f;
                    float r = dp(ctx, 1.8f);
                    c.drawRoundRect(new RectF(pad, pad, pad + box, pad + box), r, r, p);
                    c.drawRoundRect(new RectF(pad + box + gap, pad, pad + box * 2 + gap, pad + box), r, r, p);
                    c.drawRoundRect(new RectF(pad, pad + box + gap, pad + box, pad + box * 2 + gap), r, r, p);
                    c.drawRoundRect(new RectF(pad + box + gap, pad + box + gap, pad + box * 2 + gap, pad + box * 2 + gap), r, r, p);
                } else if ("Space".equals(name)) {
                    Path path = new Path();
                    RectF rf = new RectF(w * 0.14f, h * 0.16f, w * 0.86f, h * 0.72f);
                    float r = dp(ctx, 4.5f);
                    path.moveTo(rf.left + r, rf.top);
                    path.lineTo(rf.right - r, rf.top);
                    path.quadTo(rf.right, rf.top, rf.right, rf.top + r);
                    path.lineTo(rf.right, rf.bottom - r);
                    path.quadTo(rf.right, rf.bottom, rf.right - r, rf.bottom);
                    path.lineTo(w * 0.44f, rf.bottom);
                    path.lineTo(w * 0.27f, h * 0.88f);
                    path.lineTo(w * 0.27f, rf.bottom);
                    path.lineTo(rf.left + r, rf.bottom);
                    path.quadTo(rf.left, rf.bottom, rf.left, rf.bottom - r);
                    path.lineTo(rf.left, rf.top + r);
                    path.quadTo(rf.left, rf.top, rf.left + r, rf.top);
                    path.close();
                    c.drawPath(path, p);
                } else if ("Media".equals(name)) {
                    RectF rf = new RectF(w * 0.13f, h * 0.18f, w * 0.87f, h * 0.82f);
                    c.drawRoundRect(rf, dp(ctx, 3f), dp(ctx, 3f), p);
                    Paint fp = fillPaint(color);
                    c.drawCircle(w * 0.34f, h * 0.38f, dp(ctx, 1.5f), fp);
                    Path m = new Path();
                    m.moveTo(w * 0.18f, h * 0.76f);
                    m.lineTo(w * 0.42f, h * 0.50f);
                    m.lineTo(w * 0.56f, h * 0.65f);
                    m.lineTo(w * 0.70f, h * 0.52f);
                    m.lineTo(w * 0.83f, h * 0.76f);
                    c.drawPath(m, p);
                } else if ("Project".equals(name)) {
                    Path f = new Path();
                    float l = w * 0.13f, r = w * 0.87f, t = h * 0.22f, bt = h * 0.80f;
                    f.moveTo(l, t + dp(ctx, 2));
                    f.quadTo(l, t, l + dp(ctx, 2), t);
                    f.lineTo(w * 0.40f, t);
                    f.lineTo(w * 0.48f, h * 0.32f);
                    f.lineTo(r - dp(ctx, 2), h * 0.32f);
                    f.quadTo(r, h * 0.32f, r, h * 0.32f + dp(ctx, 2));
                    f.lineTo(r, bt - dp(ctx, 2));
                    f.quadTo(r, bt, r - dp(ctx, 2), bt);
                    f.lineTo(l + dp(ctx, 2), bt);
                    f.quadTo(l, bt, l, bt - dp(ctx, 2));
                    f.close();
                    c.drawPath(f, p);
                } else if ("Discover".equals(name)) {
                    float cx = w * 0.5f, cy = h * 0.5f;
                    c.drawCircle(cx, cy, w * 0.36f, p);
                    Path needle = new Path();
                    needle.moveTo(cx + w * 0.04f, cy - h * 0.21f);
                    needle.lineTo(cx + w * 0.10f, cy + h * 0.02f);
                    needle.lineTo(cx - w * 0.04f, cy + h * 0.21f);
                    needle.lineTo(cx - w * 0.10f, cy - h * 0.02f);
                    needle.close();
                    c.drawPath(needle, p);
                } else {
                    float cx = w * 0.5f, cy = h * 0.5f;
                    c.drawCircle(cx, cy, w * 0.15f, p);
                    c.drawCircle(cx, cy, w * 0.28f, strokePaint(color, st * 0.85f));
                    for (int i = 0; i < 8; i++) {
                        double ang = i * Math.PI / 4.0;
                        float x1 = cx + (float) Math.cos(ang) * w * 0.27f;
                        float y1 = cy + (float) Math.sin(ang) * h * 0.27f;
                        float x2 = cx + (float) Math.cos(ang) * w * 0.39f;
                        float y2 = cy + (float) Math.sin(ang) * h * 0.39f;
                        c.drawLine(x1, y1, x2, y2, p);
                    }
                }
                c.restore();
            }
        };
    }

    /** Authentic provider logo Drawable matching Hub v52 & Add Account v14: Claude, Gemini, Muse, ChatGPT, Grok, DeepSeek. */
    public static Drawable providerLogo(final Context ctx, final String provider, final int sizeDp) {
        final int sz = Math.round(dp(ctx, sizeDp));
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                float rad = dp(ctx, sizeDp * 0.24f);
                RectF rf = new RectF(0, 0, w, h);

                if ("Claude".equals(provider)) {
                    c.drawRoundRect(rf, rad, rad, fillPaint(0xFFD97757));
                    Paint sp = strokePaint(0xFFFFFFFF, dp(ctx, Math.max(1.4f, sizeDp * 0.062f)));
                    float cx = w * 0.5f, cy = h * 0.5f, r = w * 0.30f;
                    for (int i = 0; i < 12; i++) {
                        double a = i * Math.PI / 6.0 + 0.15;
                        float len = (i % 2 == 0) ? r : r * 0.82f;
                        c.drawLine(cx, cy, cx + (float) Math.cos(a) * len, cy + (float) Math.sin(a) * len, sp);
                    }
                } else if ("Gemini".equals(provider)) {
                    c.drawRoundRect(rf, rad, rad, fillPaint(0xFFFFFFFF));
                    c.drawRoundRect(rf, rad, rad, strokePaint(0x22000000, dp(ctx, 0.8f)));
                    float cx = w * 0.5f, cy = h * 0.5f, r = w * 0.34f;
                    Path star = new Path();
                    star.moveTo(cx, cy - r);
                    star.quadTo(cx, cy, cx + r, cy);
                    star.quadTo(cx, cy, cx, cy + r);
                    star.quadTo(cx, cy, cx - r, cy);
                    star.quadTo(cx, cy, cx, cy - r);
                    star.close();
                    Paint gp = new Paint(Paint.ANTI_ALIAS_FLAG);
                    gp.setStyle(Paint.Style.FILL);
                    gp.setShader(new LinearGradient(cx - r, cy - r, cx + r, cy + r,
                            new int[]{0xFF4285F4, 0xFF9B72CB, 0xFFD96570, 0xFF34A853},
                            null, Shader.TileMode.CLAMP));
                    c.drawPath(star, gp);
                } else if ("Muse".equals(provider)) {
                    c.drawRoundRect(rf, rad, rad, fillPaint(0xFFFFFFFF));
                    c.drawRoundRect(rf, rad, rad, strokePaint(0x22000000, dp(ctx, 0.8f)));
                    Paint mp = strokePaint(0xFF1D63ED, dp(ctx, Math.max(1.8f, sizeDp * 0.085f)));
                    Path m = new Path();
                    m.moveTo(w * 0.21f, h * 0.66f);
                    m.cubicTo(w * 0.26f, h * 0.30f, w * 0.37f, h * 0.30f, w * 0.40f, h * 0.64f);
                    m.cubicTo(w * 0.45f, h * 0.32f, w * 0.56f, h * 0.32f, w * 0.59f, h * 0.64f);
                    m.cubicTo(w * 0.64f, h * 0.35f, w * 0.75f, h * 0.35f, w * 0.79f, h * 0.62f);
                    c.drawPath(m, mp);
                } else if ("ChatGPT".equals(provider)) {
                    c.drawRoundRect(rf, rad, rad, fillPaint(0xFF1B1C24));
                    c.drawRoundRect(rf, rad, rad, strokePaint(0xFF343646, dp(ctx, 0.9f)));
                    Paint op = strokePaint(0xFFFFFFFF, dp(ctx, Math.max(1.1f, sizeDp * 0.048f)));
                    float cx = w * 0.5f, cy = h * 0.5f;
                    float loopR = w * 0.16f;
                    float off = w * 0.10f;
                    for (int i = 0; i < 6; i++) {
                        c.save();
                        c.rotate(i * 60f, cx, cy);
                        RectF loop = new RectF(cx - loopR * 0.72f, cy - off - loopR, cx + loopR * 0.72f, cy - off + loopR * 0.75f);
                        c.drawRoundRect(loop, loopR, loopR, op);
                        c.restore();
                    }
                } else {
                    // Grok ("G") & DeepSeek ("D") circular dark badges matching Add Account v14
                    c.drawOval(rf, fillPaint(0xFF42434E));
                    Paint tp = fillPaint(0xFFFFFFFF);
                    tp.setTextAlign(Paint.Align.CENTER);
                    tp.setTypeface(Typeface.DEFAULT_BOLD);
                    tp.setTextSize(h * 0.46f);
                    String ch = (provider != null && !provider.isEmpty()) ? provider.substring(0, 1).toUpperCase() : "A";
                    Paint.FontMetrics fm = tp.getFontMetrics();
                    c.drawText(ch, w * 0.5f, h * 0.5f - (fm.ascent + fm.descent) * 0.5f, tp);
                }
                c.restore();
            }
        };
    }

    /** Space landscape illustration (sky gradient + golden sun + layered green mountains) matching Create Space v5, Chat v21, Space List. */
    public static Drawable spaceLandscape(final Context ctx, final int sizeDp, final boolean tealBorder) {
        final int sz = Math.round(dp(ctx, sizeDp));
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                Path clip = new Path();
                clip.addCircle(w * 0.5f, h * 0.5f, Math.min(w, h) * 0.5f, Path.Direction.CW);
                c.save();
                c.clipPath(clip);

                Paint sky = new Paint(Paint.ANTI_ALIAS_FLAG);
                sky.setShader(new LinearGradient(0, 0, w, h * 0.8f,
                        new int[]{0xFF06C8B8, 0xFF4F86F7, 0xFF8B5CF6},
                        null, Shader.TileMode.CLAMP));
                c.drawRect(0, 0, w, h, sky);

                // Golden sun
                c.drawCircle(w * 0.48f, h * 0.40f, w * 0.21f, fillPaint(0xFFFFD86B));

                // Left mountain
                Path m1 = new Path();
                m1.moveTo(-w * 0.05f, h);
                m1.lineTo(w * 0.36f, h * 0.54f);
                m1.lineTo(w * 0.74f, h);
                m1.close();
                c.drawPath(m1, fillPaint(0xFF158467));

                // Right mountain
                Path m2 = new Path();
                m2.moveTo(w * 0.34f, h);
                m2.lineTo(w * 0.72f, h * 0.60f);
                m2.lineTo(w * 1.08f, h);
                m2.close();
                c.drawPath(m2, fillPaint(0xFF0E6853));

                c.restore();
                if (tealBorder) {
                    float st = dp(ctx, 1.5f);
                    c.drawCircle(w * 0.5f, h * 0.5f, Math.min(w, h) * 0.5f - st * 0.5f, strokePaint(0xFF00D8C8, st));
                }
                c.restore();
            }
        };
    }

    /** 3D raised small '+' FAB button matching Hub v52, Space v4, Media v14, Project v15. */
    public static Drawable fab3D(final Context ctx, final int sizeDp, final boolean lightMode) {
        final int sz = Math.round(dp(ctx, sizeDp));
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                float cx = w * 0.5f, cy = h * 0.5f, r = Math.min(w, h) * 0.5f;

                // Outer 3D base rim (bottom metallic depth)
                Paint base = new Paint(Paint.ANTI_ALIAS_FLAG);
                base.setShader(new LinearGradient(0, 0, 0, h,
                        lightMode ? new int[]{0xFFFFFFFF, 0xFFCFD6E2} : new int[]{0xFFF4F5F8, 0xFF9095A6},
                        null, Shader.TileMode.CLAMP));
                c.drawCircle(cx, cy, r - dp(ctx, 0.5f), base);

                // Raised top cap shifted slightly upward for 3D dome look
                float capR = r - dp(ctx, 2.2f);
                float capCy = cy - dp(ctx, 1.0f);
                Paint cap = new Paint(Paint.ANTI_ALIAS_FLAG);
                cap.setShader(new RadialGradient(cx - capR * 0.25f, capCy - capR * 0.30f, capR * 1.35f,
                        new int[]{0xFFFFFFFF, 0xFFF7F8FB, 0xFFDCE0EA},
                        new float[]{0f, 0.58f, 1f}, Shader.TileMode.CLAMP));
                c.drawCircle(cx, capCy, capR, cap);

                // Crisp top specular edge
                c.drawCircle(cx, capCy, capR, strokePaint(0xCCFFFFFF, dp(ctx, 1f)));

                // Crisp '+' glyph centered on cap
                Paint plus = strokePaint(0xFF12131A, dp(ctx, 2.2f));
                float arm = w * 0.19f;
                c.drawLine(cx - arm, capCy, cx + arm, capCy, plus);
                c.drawLine(cx, capCy - arm, cx, capCy + arm, plus);
                c.restore();
            }
        };
    }

    /** Media type vector icon (image, music, video, file) on colored rounded tile or standalone. */
    public static Drawable mediaTypeIcon(final Context ctx, final String type, final int color, final int sizeDp) {
        final int sz = Math.round(dp(ctx, sizeDp));
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                Paint fp = fillPaint(color);
                Paint sp = strokePaint(color, dp(ctx, Math.max(1.5f, sizeDp * 0.08f)));

                if ("music".equals(type)) {
                    // Beamed eighth notes matching Discover Media List v6
                    float lw = dp(ctx, Math.max(1.8f, sizeDp * 0.095f));
                    Paint np = strokePaint(color, lw);
                    float x1 = w * 0.36f, x2 = w * 0.72f;
                    float top1 = h * 0.24f, top2 = h * 0.18f, bot1 = h * 0.72f, bot2 = h * 0.66f;
                    c.drawLine(x1, top1, x1, bot1, np);
                    c.drawLine(x2, top2, x2, bot2, np);
                    Path beam = new Path();
                    beam.moveTo(x1, top1);
                    beam.lineTo(x2, top2);
                    beam.lineTo(x2, top2 + h * 0.13f);
                    beam.lineTo(x1, top1 + h * 0.13f);
                    beam.close();
                    c.drawPath(beam, fp);
                    c.drawOval(new RectF(w * 0.16f, bot1 - h * 0.11f, x1 + lw * 0.5f, bot1 + h * 0.11f), fp);
                    c.drawOval(new RectF(w * 0.52f, bot2 - h * 0.11f, x2 + lw * 0.5f, bot2 + h * 0.11f), fp);
                } else if ("video".equals(type)) {
                    // Clean play triangle matching Discover Media List v6
                    Path tri = new Path();
                    tri.moveTo(w * 0.32f, h * 0.22f);
                    tri.lineTo(w * 0.78f, h * 0.50f);
                    tri.lineTo(w * 0.32f, h * 0.78f);
                    tri.close();
                    Paint tp = fillPaint(color);
                    tp.setPathEffect(new CornerPathEffect(dp(ctx, 2.2f)));
                    c.drawPath(tri, tp);
                } else if ("image".equals(type)) {
                    // Sun + twin mountain peaks matching Discover Media List v6
                    c.drawCircle(w * 0.30f, h * 0.30f, w * 0.10f, fp);
                    Path m = new Path();
                    m.moveTo(w * 0.12f, h * 0.76f);
                    m.lineTo(w * 0.42f, h * 0.40f);
                    m.lineTo(w * 0.60f, h * 0.62f);
                    m.lineTo(w * 0.72f, h * 0.48f);
                    m.lineTo(w * 0.90f, h * 0.76f);
                    m.close();
                    Paint mp = fillPaint(color);
                    mp.setPathEffect(new CornerPathEffect(dp(ctx, 1.5f)));
                    c.drawPath(m, mp);
                } else {
                    // Document / file icon
                    RectF rf = new RectF(w * 0.20f, h * 0.15f, w * 0.80f, h * 0.85f);
                    c.drawRoundRect(rf, dp(ctx, 2.5f), dp(ctx, 2.5f), sp);
                    c.drawLine(w * 0.33f, h * 0.40f, w * 0.67f, h * 0.40f, sp);
                    c.drawLine(w * 0.33f, h * 0.55f, w * 0.67f, h * 0.55f, sp);
                    c.drawLine(w * 0.33f, h * 0.70f, w * 0.55f, h * 0.70f, sp);
                }
                c.restore();
            }
        };
    }

    /** Small general UI vector glyph Drawable: sun, moon, search, chevLeft, chevRight, chevDown, chevUp,
     *  backArrow, check, close, smile, camera, sendReturn, uploadArrow, downloadArrow, grid, tiles, list,
     *  folder, calendar, pencil, reply, star, pin, trash, forward, copy, more, chip, user, gauge, crown. */
    public static Drawable glyph(final Context ctx, final String kind, final int color, final int sizeDp) {
        final int sz = Math.round(dp(ctx, sizeDp));
        final float st = dp(ctx, Math.max(1.4f, sizeDp * 0.095f));
        return new BaseDrawable(sz, sz) {
            @Override
            public void draw(Canvas c) {
                Rect b = getBounds();
                float w = b.width(), h = b.height();
                c.save();
                c.translate(b.left, b.top);
                Paint p = strokePaint(color, st);
                Paint fp = fillPaint(color);
                float cx = w * 0.5f, cy = h * 0.5f;

                switch (kind) {
                    case "sun": {
                        c.drawCircle(cx, cy, w * 0.21f, p);
                        for (int i = 0; i < 8; i++) {
                            double a = i * Math.PI / 4.0;
                            c.drawLine(cx + (float) Math.cos(a) * w * 0.31f, cy + (float) Math.sin(a) * h * 0.31f,
                                    cx + (float) Math.cos(a) * w * 0.43f, cy + (float) Math.sin(a) * h * 0.43f, p);
                        }
                        break;
                    }
                    case "moon": {
                        Path m = new Path();
                        m.addCircle(cx, cy, w * 0.34f, Path.Direction.CW);
                        Path cut = new Path();
                        cut.addCircle(cx + w * 0.17f, cy - h * 0.13f, w * 0.29f, Path.Direction.CW);
                        m.op(cut, Path.Op.DIFFERENCE);
                        c.drawPath(m, fp);
                        break;
                    }
                    case "search": {
                        c.drawCircle(w * 0.44f, h * 0.44f, w * 0.27f, p);
                        c.drawLine(w * 0.64f, h * 0.64f, w * 0.85f, h * 0.85f, p);
                        break;
                    }
                    case "chevLeft": {
                        Path path = new Path();
                        path.moveTo(w * 0.64f, h * 0.20f);
                        path.lineTo(w * 0.34f, h * 0.50f);
                        path.lineTo(w * 0.64f, h * 0.80f);
                        c.drawPath(path, p);
                        break;
                    }
                    case "chevRight": {
                        Path path = new Path();
                        path.moveTo(w * 0.36f, h * 0.22f);
                        path.lineTo(w * 0.64f, h * 0.50f);
                        path.lineTo(w * 0.36f, h * 0.78f);
                        c.drawPath(path, p);
                        break;
                    }
                    case "chevDown": {
                        Path path = new Path();
                        path.moveTo(w * 0.22f, h * 0.36f);
                        path.lineTo(w * 0.50f, h * 0.64f);
                        path.lineTo(w * 0.78f, h * 0.36f);
                        c.drawPath(path, p);
                        break;
                    }
                    case "chevUp": {
                        Path path = new Path();
                        path.moveTo(w * 0.22f, h * 0.64f);
                        path.lineTo(w * 0.50f, h * 0.36f);
                        path.lineTo(w * 0.78f, h * 0.64f);
                        c.drawPath(path, p);
                        break;
                    }
                    case "backArrow": {
                        c.drawLine(w * 0.22f, cy, w * 0.80f, cy, p);
                        Path head = new Path();
                        head.moveTo(w * 0.46f, h * 0.24f);
                        head.lineTo(w * 0.20f, cy);
                        head.lineTo(w * 0.46f, h * 0.76f);
                        c.drawPath(head, p);
                        break;
                    }
                    case "check": {
                        Path path = new Path();
                        path.moveTo(w * 0.22f, h * 0.52f);
                        path.lineTo(w * 0.42f, h * 0.72f);
                        path.lineTo(w * 0.78f, h * 0.30f);
                        c.drawPath(path, p);
                        break;
                    }
                    case "close": {
                        c.drawLine(w * 0.26f, h * 0.26f, w * 0.74f, h * 0.74f, p);
                        c.drawLine(w * 0.74f, h * 0.26f, w * 0.26f, h * 0.74f, p);
                        break;
                    }
                    case "plus": {
                        c.drawLine(w * 0.24f, cy, w * 0.76f, cy, p);
                        c.drawLine(cx, h * 0.24f, cx, h * 0.76f, p);
                        break;
                    }
                    case "smile": {
                        c.drawCircle(cx, cy, w * 0.38f, p);
                        c.drawCircle(w * 0.37f, h * 0.41f, dp(ctx, 1.1f), fp);
                        c.drawCircle(w * 0.63f, h * 0.41f, dp(ctx, 1.1f), fp);
                        RectF arc = new RectF(w * 0.33f, h * 0.38f, w * 0.67f, h * 0.68f);
                        c.drawArc(arc, 20, 140, false, p);
                        break;
                    }
                    case "camera": {
                        RectF body = new RectF(w * 0.14f, h * 0.28f, w * 0.86f, h * 0.78f);
                        c.drawRoundRect(body, dp(ctx, 2.5f), dp(ctx, 2.5f), p);
                        Path top = new Path();
                        top.moveTo(w * 0.34f, h * 0.28f);
                        top.lineTo(w * 0.40f, h * 0.18f);
                        top.lineTo(w * 0.60f, h * 0.18f);
                        top.lineTo(w * 0.66f, h * 0.28f);
                        c.drawPath(top, p);
                        c.drawCircle(cx, h * 0.54f, w * 0.14f, p);
                        break;
                    }
                    case "sendReturn": {
                        Path path = new Path();
                        path.moveTo(w * 0.70f, h * 0.24f);
                        path.lineTo(w * 0.70f, h * 0.58f);
                        path.lineTo(w * 0.26f, h * 0.58f);
                        c.drawPath(path, p);
                        Path head = new Path();
                        head.moveTo(w * 0.44f, h * 0.40f);
                        head.lineTo(w * 0.24f, h * 0.58f);
                        head.lineTo(w * 0.44f, h * 0.76f);
                        c.drawPath(head, p);
                        break;
                    }
                    case "uploadArrow": {
                        c.drawLine(cx, h * 0.78f, cx, h * 0.22f, p);
                        Path head = new Path();
                        head.moveTo(w * 0.26f, h * 0.46f);
                        head.lineTo(cx, h * 0.22f);
                        head.lineTo(w * 0.74f, h * 0.46f);
                        c.drawPath(head, p);
                        break;
                    }
                    case "downloadArrow": {
                        c.drawLine(cx, h * 0.22f, cx, h * 0.76f, p);
                        Path head = new Path();
                        head.moveTo(w * 0.28f, h * 0.54f);
                        head.lineTo(cx, h * 0.78f);
                        head.lineTo(w * 0.72f, h * 0.54f);
                        c.drawPath(head, p);
                        break;
                    }
                    case "grid": {
                        float r = dp(ctx, 1.4f);
                        c.drawRoundRect(new RectF(w * 0.15f, h * 0.15f, w * 0.45f, h * 0.45f), r, r, fp);
                        c.drawRoundRect(new RectF(w * 0.55f, h * 0.15f, w * 0.85f, h * 0.45f), r, r, fp);
                        c.drawRoundRect(new RectF(w * 0.15f, h * 0.55f, w * 0.45f, h * 0.85f), r, r, fp);
                        c.drawRoundRect(new RectF(w * 0.55f, h * 0.55f, w * 0.85f, h * 0.85f), r, r, fp);
                        break;
                    }
                    case "tiles": {
                        float r = dp(ctx, 1.6f);
                        c.drawRoundRect(new RectF(w * 0.15f, h * 0.18f, w * 0.46f, h * 0.82f), r, r, fp);
                        c.drawRoundRect(new RectF(w * 0.54f, h * 0.18f, w * 0.85f, h * 0.82f), r, r, fp);
                        break;
                    }
                    case "list": {
                        float rad = dp(ctx, 1.3f);
                        float[] ys = {0.26f, 0.50f, 0.74f};
                        for (float y : ys) {
                            c.drawCircle(w * 0.20f, h * y, rad, fp);
                            c.drawLine(w * 0.36f, h * y, w * 0.84f, h * y, p);
                        }
                        break;
                    }
                    case "bars": {
                        float[] ys = {0.28f, 0.50f, 0.72f};
                        for (float y : ys) c.drawLine(w * 0.16f, h * y, w * 0.84f, h * y, p);
                        break;
                    }
                    case "calendar": {
                        RectF rf = new RectF(w * 0.16f, h * 0.24f, w * 0.84f, h * 0.84f);
                        c.drawRoundRect(rf, dp(ctx, 2f), dp(ctx, 2f), p);
                        c.drawLine(w * 0.16f, h * 0.42f, w * 0.84f, h * 0.42f, p);
                        c.drawLine(w * 0.34f, h * 0.14f, w * 0.34f, h * 0.30f, p);
                        c.drawLine(w * 0.66f, h * 0.14f, w * 0.66f, h * 0.30f, p);
                        break;
                    }
                    case "pencil": {
                        Path pen = new Path();
                        pen.moveTo(w * 0.22f, h * 0.78f);
                        pen.lineTo(w * 0.30f, h * 0.58f);
                        pen.lineTo(w * 0.68f, h * 0.20f);
                        pen.lineTo(w * 0.80f, h * 0.32f);
                        pen.lineTo(w * 0.42f, h * 0.70f);
                        pen.close();
                        c.drawPath(pen, fp);
                        break;
                    }
                    case "folder": {
                        Path f = new Path();
                        f.moveTo(w * 0.14f, h * 0.28f);
                        f.lineTo(w * 0.42f, h * 0.28f);
                        f.lineTo(w * 0.50f, h * 0.38f);
                        f.lineTo(w * 0.86f, h * 0.38f);
                        f.lineTo(w * 0.86f, h * 0.78f);
                        f.lineTo(w * 0.14f, h * 0.78f);
                        f.close();
                        c.drawPath(f, fp);
                        break;
                    }
                    case "reply": {
                        Path head = new Path();
                        head.moveTo(w * 0.44f, h * 0.24f);
                        head.lineTo(w * 0.18f, h * 0.46f);
                        head.lineTo(w * 0.44f, h * 0.68f);
                        c.drawPath(head, p);
                        Path tail = new Path();
                        tail.moveTo(w * 0.20f, h * 0.46f);
                        tail.lineTo(w * 0.62f, h * 0.46f);
                        tail.quadTo(w * 0.82f, h * 0.46f, w * 0.82f, h * 0.74f);
                        c.drawPath(tail, p);
                        break;
                    }
                    case "forward": {
                        Path head = new Path();
                        head.moveTo(w * 0.56f, h * 0.24f);
                        head.lineTo(w * 0.82f, h * 0.46f);
                        head.lineTo(w * 0.56f, h * 0.68f);
                        c.drawPath(head, p);
                        Path tail = new Path();
                        tail.moveTo(w * 0.80f, h * 0.46f);
                        tail.lineTo(w * 0.38f, h * 0.46f);
                        tail.quadTo(w * 0.18f, h * 0.46f, w * 0.18f, h * 0.74f);
                        c.drawPath(tail, p);
                        break;
                    }
                    case "star": {
                        Path stp = new Path();
                        for (int i = 0; i < 10; i++) {
                            double a = i * Math.PI / 5.0 - Math.PI / 2.0;
                            float r = (i % 2 == 0) ? w * 0.38f : w * 0.17f;
                            float x = cx + (float) Math.cos(a) * r;
                            float y = cy + (float) Math.sin(a) * r;
                            if (i == 0) stp.moveTo(x, y); else stp.lineTo(x, y);
                        }
                        stp.close();
                        c.drawPath(stp, p);
                        break;
                    }
                    case "pin": {
                        c.drawLine(w * 0.36f, h * 0.22f, w * 0.78f, h * 0.50f, p);
                        c.drawLine(w * 0.26f, h * 0.46f, w * 0.64f, h * 0.72f, p);
                        c.drawLine(w * 0.45f, h * 0.59f, w * 0.22f, h * 0.82f, p);
                        c.drawLine(w * 0.44f, h * 0.27f, w * 0.32f, h * 0.49f, p);
                        c.drawLine(w * 0.71f, h * 0.45f, w * 0.58f, h * 0.68f, p);
                        break;
                    }
                    case "trash": {
                        c.drawLine(w * 0.22f, h * 0.28f, w * 0.78f, h * 0.28f, p);
                        c.drawLine(w * 0.38f, h * 0.20f, w * 0.62f, h * 0.20f, p);
                        RectF bin = new RectF(w * 0.28f, h * 0.28f, w * 0.72f, h * 0.82f);
                        c.drawRoundRect(bin, dp(ctx, 2f), dp(ctx, 2f), p);
                        c.drawLine(w * 0.43f, h * 0.42f, w * 0.43f, h * 0.68f, p);
                        c.drawLine(w * 0.57f, h * 0.42f, w * 0.57f, h * 0.68f, p);
                        break;
                    }
                    case "copy": {
                        c.drawRoundRect(new RectF(w * 0.34f, h * 0.20f, w * 0.78f, h * 0.68f), dp(ctx, 2f), dp(ctx, 2f), p);
                        c.drawRoundRect(new RectF(w * 0.22f, h * 0.32f, w * 0.66f, h * 0.80f), dp(ctx, 2f), dp(ctx, 2f), p);
                        break;
                    }
                    case "more": {
                        float r = dp(ctx, 1.6f);
                        c.drawCircle(cx, h * 0.24f, r, fp);
                        c.drawCircle(cx, h * 0.50f, r, fp);
                        c.drawCircle(cx, h * 0.76f, r, fp);
                        break;
                    }
                    case "chip": {
                        c.drawRoundRect(new RectF(w * 0.26f, h * 0.26f, w * 0.74f, h * 0.74f), dp(ctx, 2f), dp(ctx, 2f), p);
                        c.drawRect(w * 0.40f, h * 0.40f, w * 0.60f, h * 0.60f, fp);
                        float[] pos = {0.36f, 0.50f, 0.64f};
                        for (float k : pos) {
                            c.drawLine(w * k, h * 0.12f, w * k, h * 0.26f, p);
                            c.drawLine(w * k, h * 0.74f, w * k, h * 0.88f, p);
                        }
                        break;
                    }
                    case "user": {
                        c.drawCircle(cx, cy, w * 0.42f, fillPaint(0xFF5B4B8A));
                        c.drawCircle(cx, cy, w * 0.42f, strokePaint(0xFFFFFFFF, dp(ctx, 1f)));
                        c.drawCircle(cx, h * 0.38f, w * 0.15f, fillPaint(0xFFF5D0C5));
                        RectF sh = new RectF(w * 0.24f, h * 0.58f, w * 0.76f, h * 0.94f);
                        c.drawArc(sh, 180, 180, true, fillPaint(0xFFF5D0C5));
                        break;
                    }
                    case "gauge": {
                        RectF arc = new RectF(w * 0.16f, h * 0.24f, w * 0.84f, h * 0.90f);
                        c.drawArc(arc, 180, 180, false, strokePaint(0xFF22C55E, dp(ctx, 2.2f)));
                        c.drawLine(cx, h * 0.62f, w * 0.68f, h * 0.36f, strokePaint(0xFFFFFFFF, dp(ctx, 1.8f)));
                        c.drawCircle(cx, h * 0.62f, dp(ctx, 2f), fillPaint(0xFFFFFFFF));
                        break;
                    }
                    case "crown": {
                        Path cr = new Path();
                        cr.moveTo(w * 0.16f, h * 0.74f);
                        cr.lineTo(w * 0.16f, h * 0.32f);
                        cr.lineTo(w * 0.38f, h * 0.52f);
                        cr.lineTo(cx, h * 0.26f);
                        cr.lineTo(w * 0.62f, h * 0.52f);
                        cr.lineTo(w * 0.84f, h * 0.32f);
                        cr.lineTo(w * 0.84f, h * 0.74f);
                        cr.close();
                        c.drawPath(cr, fillPaint(0xFFFACC15));
                        break;
                    }
                }
                c.restore();
            }
        };
    }
}
