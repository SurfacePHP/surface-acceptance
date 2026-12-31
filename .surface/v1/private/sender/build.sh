#!/usr/bin/env bash
set -euo pipefail
umask 077
apk="$(realpath -m -- "${1:?Expected new output file}")"
[[ ! -e "$apk" && ! -L "$apk" ]]
cd "$(dirname "$0")"
tools="${ANDROID_HOME:?}/build-tools/36.0.0"
jar="$ANDROID_HOME/platforms/android-36/android.jar"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
javac --release 11 -classpath "$jar" -d "$work/classes" ./*.java
mapfile -d '' classes < <(find "$work/classes" -name '*.class' -print0)
"$tools/d8" --lib "$jar" --min-api 33 --output "$work" "${classes[@]}"
"$tools/aapt" package -M AndroidManifest.xml -I "$jar" -F "$work/app.apk"
(cd "$work" && "$tools/aapt" add app.apk classes.dex)
keytool -genkeypair -keystore "$work/test.jks" -storepass android -keypass android \
    -alias fixture -keyalg RSA -dname CN=Fixture -validity 1
"$tools/apksigner" sign --ks "$work/test.jks" --ks-pass pass:android --out "$apk" "$work/app.apk"
"$tools/apksigner" verify "$apk"
sha256sum "$apk"
