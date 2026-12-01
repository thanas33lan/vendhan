package com.codewemedia.billing;

import android.os.Bundle;
import android.webkit.WebView;
import androidx.activity.OnBackPressedCallback;
import com.getcapacitor.BridgeActivity;

/**
 * The phone's back button goes to the app (appBack() in www/app.js): it closes an open sheet, steps back one screen,
 * or from a tab goes to Home. Only on Home, pressed twice, does it leave the app.
 */
public class MainActivity extends BridgeActivity {
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                WebView web = getBridge() != null ? getBridge().getWebView() : null;
                if (web == null) { finish(); return; }
                web.evaluateJavascript("(function(){try{return window.appBack?!!window.appBack():false}catch(e){return false}})()", result -> {
                    if (!"true".equals(result)) finish();
                });
            }
        });
    }
}
