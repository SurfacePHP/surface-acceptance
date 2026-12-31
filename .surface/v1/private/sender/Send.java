package dev.surfacephp.sender;

import android.app.Activity;
import android.content.ClipData;
import android.content.Intent;
import android.net.Uri;
import android.os.Bundle;
import java.util.ArrayList;

public final class Send extends Activity {
    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        String kind = getIntent().getStringExtra("kind");
        boolean pair = "pair".equals(kind) || "broken".equals(kind);
        Intent share = new Intent(pair ? Intent.ACTION_SEND_MULTIPLE : Intent.ACTION_SEND);
        share.setType("text/plain").setPackage("dev.surfacephp.incoming");
        if ("text".equals(kind)) {
            share.putExtra(Intent.EXTRA_TEXT, "https://sample.invalid/share");
        } else {
            ArrayList<Uri> files = new ArrayList<>();
            files.add(Uri.parse("content://dev.surfacephp.sender.files/alpha"));
            if (pair) files.add(Uri.parse("content://dev.surfacephp.sender.files/" +
                    ("broken".equals(kind) ? "absent" : "bravo")));
            ClipData clip = ClipData.newUri(getContentResolver(), "Fixture", files.get(0));
            if (pair) {
                share.putParcelableArrayListExtra(Intent.EXTRA_STREAM, files);
                clip.addItem(new ClipData.Item(files.get(1)));
            } else {
                share.putExtra(Intent.EXTRA_STREAM, files.get(0));
            }
            share.setClipData(clip);
            share.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        }
        startActivity(share);
        finish();
    }
}
