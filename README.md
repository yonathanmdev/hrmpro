# Bootstrap based HRM system

## Server installation

Follow [requirement.txt](requirement.txt) for Ubuntu/Apache and cPanel setup.
You will need a matching HRM database and the `public/dist` and `public/plugins`
directories from a complete release. Review the production warnings before
using employee data.

## Steps to pull and push to git
- git checkout main   // to switch to main branch
- git pull             // to pull the leatest
- git checkout -b branchname    // to create branch
- git add .     // to prepare for push
- git commit -m"message"
- git push    

## Upload limits

HRM reads these optional settings from the project root's `.env`. Each value
is a positive whole number in MB (1,048,576 bytes). Missing or invalid values
use the defaults shown below.

| Setting | Default | Files |
| --- | ---: | --- |
| `EMPLOYEE_UPLOAD_MAX_MB` | 150 | File 201 and guarantor letter on employee registration and edit |
| `EMPLOYEE_PHOTO_MAX_MB` | 5 | Employee photo on registration and edit |
| `DEFAULT_UPLOAD_MAX_MB` | 10 | All other uploads, including employee archive attachments |

PHP and web server limits still apply. With `upload_max_filesize=150M` and
`post_max_size=170M`, the files and other fields in a single submission must
fit within 170 MB. Uploading two 150 MB documents together exceeds that limit.

Run `php tests/upload-limits.php` to check the size rules without a database.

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
