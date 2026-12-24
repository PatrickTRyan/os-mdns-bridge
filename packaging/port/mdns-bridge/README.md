# Port overlay: net/mdns-bridge

A copy of the FreeBSD port `net/mdns-bridge` with `DISTVERSION` raised to a
release that FreeBSD has not packaged yet. While this directory exists,
`packaging/build-repo.sh` builds mdns-bridge from it with the ports framework
instead of taking FreeBSD's package. The result is the same package FreeBSD
will build: same name, origin, rc script and file list.

Only `Makefile` (`DISTVERSION`) and `distinfo` differ from the official port.

## Updating to another upstream release

1. Set `DISTVERSION` in `Makefile`.
2. Regenerate `distinfo` (SHA256 and SIZE of the GitHub tarball):

   ```sh
   v=4.0.0
   f=dennypage-mdns-bridge-v${v}_GH0.tar.gz
   fetch -o $f https://codeload.github.com/dennypage/mdns-bridge/tar.gz/v${v}
   printf 'TIMESTAMP = %s\nSHA256 (%s) = %s\nSIZE (%s) = %s\n' \
       "$(date +%s)" "$f" "$(sha256 -q $f)" "$f" "$(stat -f %z $f)" > distinfo
   ```

3. Check the upstream changes for configuration compatibility before
   releasing (the plugin generates mdns-bridge.conf).

## Removing the overlay

When FreeBSD's `net/mdns-bridge` package reaches this version (check
<https://www.freshports.org/net/mdns-bridge/>), delete this directory. The
next build uses FreeBSD's package again. Installed systems see no change,
because the version is the same.
