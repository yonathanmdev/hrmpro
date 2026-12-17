# Bootstrap based HRM system
## Steps to pull and push to git
- git checkout main   // to switch to main branch
- git pull             // to pull the leatest
- git checkout -b branchname    // to create branch
- git add .     // to prepare for push
- git commit -m"message"
- git push    

## Lossless upload optimization

New uploads keep their PDF, JPEG or PNG format. The server keeps the original
when an optimizer is unavailable, a check fails or the result is no smaller.
Encrypted PDFs and PDFs with forms or signature markers are left untouched.
Existing uploads, including ZIP archives, are unchanged.

On Ubuntu, install the tools on the server that runs PHP.

```sh
sudo apt-get install qpdf libjpeg-turbo-progs optipng coreutils util-linux
```

PHP needs `proc_open` and `proc_close` for optimization. HRM looks for
`qpdf`, `jpegtran` and `optipng` in `/usr/local/bin`, `/usr/bin` and the project's
`vendor/bin`. It uses `/usr/bin/timeout` and `/usr/bin/prlimit` to bound resource
use. On shared hosting, check tool availability with the provider.

Upload limits apply to the original request. Optimization happens after upload.
Run `php tests/upload-optimizer.php` with the tools and PHP GD installed to
check compression, image fidelity and fallback behavior on temporary files.
