#!/usr/bin/env bash
set -euo pipefail
test "$RUNNER_ENVIRONMENT" = github-hosted
echo "$ARCHIVE  extra.tar" | sha256sum -c -
tar -xf extra.tar
echo "$CATALOG  extra/catalog/catalog.json" | sha256sum -c -
php ci/inventory.php
cp -a .surface upstream/
unzip -q candidate.zip -d candidate
if [[ $SUITE == kit ]]; then
  artifact="SurfacePHP-1.0.0-rc.7-linux-x64"
  jq -e --arg name "$artifact.zip" '.source.sha==env.SDK_SHA and .source.tree==env.SDK_TREE and .result.archive.name==$name and
    .source.version=="1.0.0-rc.7" and .result.source.sha==env.SDK_SHA and .result.source.version==.source.version' candidate/linux-x64.json
  jq -r '.result.archive | "\(.sha256)  candidate/\(.name)"' candidate/linux-x64.json | sha256sum -c -
  unzip -q "candidate/$artifact.zip" -d candidate
  mv "candidate/$artifact" candidate/release
  cmp candidate/linux-x64.sha256 candidate/release/SHA256SUMS
  (cd candidate/release && sha256sum --strict --quiet -c SHA256SUMS)
  test ! -e candidate/release/INTEGRATION-ONLY.txt
  jq -e '.sdk=="1.0.0-rc.7" and .channel=="prerelease" and .source.sha==env.SDK_SHA' candidate/release/versions.json
fi
echo 'b98d94e7a2e00e4dba8ff75535d463f74e460a8a81b5baf94da41dfe1ef3a04f  candidate/release/surface-sdk-linux-x64.zip' | sha256sum -c -
echo '62f81f1c37ce347ebc5d8cf93dbe6062ce469048be50e2fe31b7492e2ddbc2e6  candidate/release/catalog/catalog.json' | sha256sum -c -
mkdir reports
jq --arg suite "$SUITE" --arg workflow "$GITHUB_SHA" --arg run "$GITHUB_RUN_ID" --arg attempt "$GITHUB_RUN_ATTEMPT" \
  '. + {suite:$suite,workflow:$workflow,run:$run,attempt:$attempt}' extra/versions.json > reports/identity.json
cd upstream
sudo apt-get -o Acquire::Retries=3 update -qq
deps=(libsecret-1-0 libgtk-4-1 libwebkitgtk-6.0-4 libasound2t64 gstreamer1.0-plugins-base gstreamer1.0-plugins-good
  libzip4t64 libonig5 libsodium23 libcurl4t64 libicu74 libfido2-dev libsqlite3-dev xvfb xauth at-spi2-core mesa-vulkan-drivers
  imagemagick tesseract-ocr tesseract-ocr-rus zbar-tools qrencode fonts-dejavu-core dbus-x11 xclip libglib2.0-bin)
case "$SUITE" in
  apple) deps+=(clang lld cmake libffi-dev libxml2-dev libxslt1-dev libgnutls28-dev libicu-dev libavahi-client-dev libcurl4-openssl-dev libblocksruntime-dev) ;;
  cross) deps+=(llvm) ;;
  linux) deps+=(zenity mpv libmpv2 ffmpeg xdotool) ;;
  android-*) deps+=(ffmpeg) ;;
esac
sudo apt-get install --no-install-recommends -y "${deps[@]}"
bash tests/ci-image-tools.sh
case "$SUITE" in
  apple) php tests/build-objc-mocks.php "$RUNNER_TEMP/objc" --download -j 3 ;;
  linux|linux-lab)
    cargo build --locked --manifest-path tests/x11/Cargo.toml --target-dir tests/x11/target
    if [[ $SUITE == linux && ! -e /usr/lib/libc.so.6 ]]; then
      sudo ln -s /lib/x86_64-linux-gnu/libc.so.6 /usr/lib/libc.so.6
    fi ;;
esac
if [[ "$SUITE" == *-lab ]]; then
  V1_SCOPE="/sys/fs/cgroup$(cut -d: -f3 /proc/self/cgroup)" php .surface/v1/private/webauthn/cache.php
fi
if [[ "$SUITE" == android-* ]]; then
  "$ANDROID_HOME/cmdline-tools/latest/bin/sdkmanager" platform-tools 'platforms;android-36' 'build-tools;36.0.0'
  test -c /dev/kvm
  sudo chgrp kvm /dev/kvm
  sudo usermod -aG kvm "$USER"
  sudo chmod g+rw /dev/kvm
  export SURFACE_ANDROID_EMULATOR_SDK="$ANDROID_HOME" SURFACE_ANDROID_PARTITION_MB=2048
  sg kvm -c 'exec bash tests/setup-android-emulator.sh'
  if [[ "$SUITE" != android-persistence ]]; then
    curl -fsSL --retry 3 https://services.gradle.org/distributions/gradle-8.14.5-bin.zip -o "$RUNNER_TEMP/gradle.zip"
    echo "6f74b601422d6d6fc4e1f9a1ab6522f642c2fdcbc15ae33ebd30ba3d7198e854  $RUNNER_TEMP/gradle.zip" | sha256sum -c -
    unzip -q "$RUNNER_TEMP/gradle.zip" -d "$RUNNER_TEMP"
    export JAVA_HOME="$JAVA_HOME_17_X64" GRADLE_USER_HOME="$RUNNER_TEMP/gradle-home"
    # Warm the selected Maven graph and AGP build tools before going offline.
    warm="$RUNNER_TEMP/prepare"
    mkdir -p "$warm/plugin-java"
    cp platform/android/libraries.gradle "$warm/build.gradle"
    echo "rootProject.name = 'surface'" > "$warm/settings.gradle"
    echo 'android.useAndroidX=true' > "$warm/gradle.properties"
    echo '<manifest xmlns:android="http://schemas.android.com/apk/res/android"><application/></manifest>' > "$warm/AndroidManifest.xml"
    echo 'package dev.surfacephp.fixture; public final class Warmup {}' > "$warm/plugin-java/Warmup.java"
    php -r '
      require ".surface/v1/private/probe.php";
      $group = substr(getenv("SUITE"), 8);
      $deps = [];
      foreach (["../extra/catalog", "../candidate/release/catalog"] as $dir) {
          foreach (readJson("$dir/catalog.json")->packages as $name => $pin) {
              if ($name === "surfacephp/dev-client" || ($group !== "lab" && !in_array(basename($name), PROBE_GROUPS[$group], true))) continue;
              $zip = apkFile("$dir/packages/" . basename($name) . "-$pin->version.zip");
              $spec = json_decode($zip->getFromName("composer.json"), flags: JSON_THROW_ON_ERROR);
              $zip->close();
              foreach ($spec->extra->surfacephp->android->maven ?? [] as $id) {
                  ensure(preg_match("/^[\w.-]+:[\w.-]+:\d[\w.-]*$/D", $id), "Unpinned dependency");
                  $deps[$id] = true;
              }
          }
      }
      ensure($deps !== [], "Missing dependency graph");
      writeJson($argv[1], array_keys($deps));
    ' "$warm/maven.json"
    timeout -k 30s 9m "$RUNNER_TEMP/gradle-8.14.5/bin/gradle" -p "$warm" --max-workers=2 --no-daemon \
      '-Dorg.gradle.jvmargs=-Xmx4096m -XX:ActiveProcessorCount=2 -XX:+ExitOnOutOfMemoryError' \
      -PsurfaceId=dev.surfacephp.fixture assembleRelease
    if [[ $SUITE == android-lab ]]; then
      aars=("$GRADLE_USER_HOME"/caches/modules-2/files-2.1/com.stripe/stripe-3ds2-android/23.26.0/*/stripe-3ds2-android-23.26.0.aar)
      test "${#aars[@]}" = 1
      echo "b96e21cec6be0328fc2b741af45b39a97e48548dc528996b13e03706566b262b  ${aars[0]}" | sha256sum -c -
      php -r '
        require ".surface/v1/private/build-lab.php";
        $zip = apkFile($argv[1]);
        foreach (LAB_STRIPE_CERTS as $name => $pin) {
            ensure(hash("sha256", $zip->getFromName($name)) === $pin, "Unexpected certificate: $name");
        }
        echo "PASS 5 Stripe directory server certificates\n";
      ' "${aars[0]}"
    fi
  fi
fi
