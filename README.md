# SurfacePHP plugin acceptance

Integration fixtures for [SurfacePHP b56b2f6](https://github.com/SurfacePHP/surface/commit/b56b2f6223578cdedd7217a1212dbe4ea1cadd62).
These snapshots are for testing only. They do not publish Composer packages or SDK updates.

* [16 additional plugins](.surface/dev-plugins) and [Lab and test drivers](.surface/v1/private)
  retain their original paths for the SDK tools. The `private` directory name is historical.
* `sources.json` records the 505 original file hashes. `ci/inventory.php` pins one subsequent
  change to Windows in-app purchases: reject unsupported operations before WinRT initialization
  and join completed Store workers before returning the result. The inventory also pins changes
  to eight test drivers for TLS rejection, media output, provider settings, Android
  notification permissions, Lab builds and preview. The Lab checks each packaged Stripe 3DS2
  certificate against the [original assets](https://github.com/stripe/stripe-android/tree/v23.26.0/3ds2sdk/src/main/assets)
  and the pinned Maven archive. `baseline.json` identifies the earlier
  catalog. Locally compiled binaries are excluded. Actions builds new libraries, checks the
  ABI and records a separate catalog digest for the hosted run.
* The [public SDK acceptance](https://github.com/SurfacePHP/surface/actions/runs/52964365154)
  covers the base SDK. The additional tests use synthetic providers and disposable environments.
  They do not establish production payment, identity, store or hardware support.
