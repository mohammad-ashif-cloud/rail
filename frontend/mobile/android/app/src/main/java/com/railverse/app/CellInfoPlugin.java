package com.railverse.app;

import android.Manifest;
import android.content.Context;
import android.content.pm.PackageManager;
import android.os.Build;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.telephony.CellIdentityGsm;
import android.telephony.CellIdentityLte;
import android.telephony.CellIdentityNr;
import android.telephony.CellIdentityWcdma;
import android.telephony.CellInfo;
import android.telephony.CellInfoGsm;
import android.telephony.CellInfoLte;
import android.telephony.CellInfoNr;
import android.telephony.CellInfoWcdma;
import android.telephony.TelephonyManager;
import androidx.core.content.ContextCompat;
import com.getcapacitor.JSArray;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;
import java.util.List;
import java.util.concurrent.atomic.AtomicBoolean;

/**
 * The mobile network cells the phone sees right now (network identifiers only: radio, MCC, MNC, LAC/TAC, cell id).
 * Sent with a shared GPS point so the server learns where cells are heard along railway lines
 * (docs/crowd-positions.md). Needs the location permission the GPS tracking already asked for; never asks itself.
 */
@CapacitorPlugin(name = "CellInfo")
public class CellInfoPlugin extends Plugin {

    /**
     * Neighbour cells the modem has not refreshed for this long are probably out of range by now. The connected cell
     * is always current, however old its report: an idle modem does not re-report a cell that has not changed.
     */
    private static final long MAX_NEIGHBOUR_AGE_NANOS = 60_000_000_000L;

    /** How long to wait for a fresh scan (Android 10+) before using the modem's last report. */
    private static final long FRESH_SCAN_TIMEOUT_MS = 3_000;

    @PluginMethod
    public void scan(PluginCall call) {
        Context context = getContext();
        TelephonyManager telephony = (TelephonyManager) context.getSystemService(Context.TELEPHONY_SERVICE);
        boolean allowed = ContextCompat.checkSelfPermission(context, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED;
        if (telephony == null || !allowed) {
            call.resolve(result(null));
            return;
        }
        if (Build.VERSION.SDK_INT < 29) {
            call.resolve(result(cached(telephony)));
            return;
        }

        AtomicBoolean answered = new AtomicBoolean(false);
        Handler main = new Handler(Looper.getMainLooper());
        Runnable fallback = () -> {
            if (answered.compareAndSet(false, true)) call.resolve(result(cached(telephony)));
        };
        main.postDelayed(fallback, FRESH_SCAN_TIMEOUT_MS);
        try {
            telephony.requestCellInfoUpdate(
                context.getMainExecutor(),
                new TelephonyManager.CellInfoCallback() {
                    @Override
                    public void onCellInfo(List<CellInfo> infos) {
                        main.removeCallbacks(fallback);
                        if (answered.compareAndSet(false, true)) call.resolve(result(infos));
                    }

                    @Override
                    public void onError(int errorCode, Throwable detail) {
                        main.removeCallbacks(fallback);
                        fallback.run();
                    }
                }
            );
        } catch (SecurityException e) {
            main.removeCallbacks(fallback);
            fallback.run();
        }
    }

    private static List<CellInfo> cached(TelephonyManager telephony) {
        try {
            return telephony.getAllCellInfo();
        } catch (SecurityException e) {
            return null;
        }
    }

    private static JSObject result(List<CellInfo> infos) {
        JSArray cells = new JSArray();
        if (infos != null) {
            long now = SystemClock.elapsedRealtimeNanos();
            for (CellInfo info : infos) {
                if (!info.isRegistered() && now - info.getTimeStamp() > MAX_NEIGHBOUR_AGE_NANOS) continue;
                JSObject cell = describe(info);
                if (cell != null) cells.put(cell);
            }
        }
        JSObject result = new JSObject();
        result.put("cells", cells);
        return result;
    }

    /** Null when the cell is of an unsupported type or does not report its full identity (common for neighbours). */
    @SuppressWarnings("deprecation") // getMcc()/getMnc(): the only way before Android 9.
    private static JSObject describe(CellInfo info) {
        if (info instanceof CellInfoLte) {
            CellIdentityLte id = ((CellInfoLte) info).getCellIdentity();
            return cell("lte", Build.VERSION.SDK_INT >= 28 ? parse(id.getMccString()) : id.getMcc(),
                Build.VERSION.SDK_INT >= 28 ? parse(id.getMncString()) : id.getMnc(), id.getTac(), id.getCi(), info.isRegistered());
        }
        if (info instanceof CellInfoGsm) {
            CellIdentityGsm id = ((CellInfoGsm) info).getCellIdentity();
            return cell("gsm", Build.VERSION.SDK_INT >= 28 ? parse(id.getMccString()) : id.getMcc(),
                Build.VERSION.SDK_INT >= 28 ? parse(id.getMncString()) : id.getMnc(), id.getLac(), id.getCid(), info.isRegistered());
        }
        if (info instanceof CellInfoWcdma) {
            CellIdentityWcdma id = ((CellInfoWcdma) info).getCellIdentity();
            return cell("wcdma", Build.VERSION.SDK_INT >= 28 ? parse(id.getMccString()) : id.getMcc(),
                Build.VERSION.SDK_INT >= 28 ? parse(id.getMncString()) : id.getMnc(), id.getLac(), id.getCid(), info.isRegistered());
        }
        if (Build.VERSION.SDK_INT >= 29 && info instanceof CellInfoNr) {
            CellIdentityNr id = (CellIdentityNr) ((CellInfoNr) info).getCellIdentity();
            return cell("nr", parse(id.getMccString()), parse(id.getMncString()), id.getTac(), id.getNci(), info.isRegistered());
        }
        return null;
    }

    private static JSObject cell(String radio, int mcc, int mnc, int area, long cid, boolean registered) {
        // Integer.MAX_VALUE / Long.MAX_VALUE mean "unavailable" in the Android API.
        if (mcc < 100 || mcc > 999 || mnc < 0 || mnc > 999) return null;
        if (area < 0 || area == Integer.MAX_VALUE || cid < 0 || cid == Integer.MAX_VALUE || cid == Long.MAX_VALUE) return null;
        JSObject cell = new JSObject();
        cell.put("radio", radio);
        cell.put("mcc", mcc);
        cell.put("mnc", mnc);
        cell.put("area", area);
        cell.put("cid", cid);
        cell.put("registered", registered);
        return cell;
    }

    private static int parse(String value) {
        if (value == null) return -1;
        try {
            return Integer.parseInt(value);
        } catch (NumberFormatException e) {
            return -1;
        }
    }
}
