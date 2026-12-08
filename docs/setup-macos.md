# Run POTVMS on macOS (Intel Mac, Ventura)

This guide replaces XAMPP with Homebrew, which installs PHP 8.2, MariaDB 10.11 and Composer. At the end you run the same two commands as on Windows: a web server on port 8000 and the background worker.

| On Windows (XAMPP) | On macOS (this guide) |
|---|---|
| `C:\xampp\mysql\bin\mysqld.exe … --standalone` or **Start MySQL** in XAMPP | `brew services start mariadb@10.11` |
| `php -S localhost:8000 -t public public/index.php` | the same command |
| `php bin/worker.php` | the same command |

All paths below are for an **Intel** Mac, where Homebrew lives in `/usr/local`. On Apple Silicon it would be `/opt/homebrew`.

---

## 1. Apple command-line tools

This installs git, make and a compiler.

```bash
xcode-select --install
```

## 2. Homebrew

```bash
/bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"
eval "$(/usr/local/bin/brew shellenv)"
brew --version
```

> Homebrew no longer fully supports Ventura on Intel, so it may say it is **building from source**. That is slow (PHP can take 20–40 minutes) but it works. Let it finish.

## 3. PHP 8.2

```bash
brew install php@8.2
echo 'export PATH="/usr/local/opt/php@8.2/bin:/usr/local/opt/php@8.2/sbin:$PATH"' >> ~/.zshrc
source ~/.zshrc

php -v            # must say PHP 8.2.x
php -m | grep -Ei 'mbstring|openssl|pdo_mysql|zlib|dom|iconv|gd|pcntl'
```

That `grep` should list all eight extensions. Homebrew's PHP includes them all.

If `brew install php@8.2` says the formula is disabled or missing, use this tap instead:

```bash
brew tap shivammathur/php
brew install shivammathur/php/php@8.2
brew link --overwrite --force shivammathur/php/php@8.2
```

POTVMS accepts document uploads up to 5 MB, but PHP's default limit is 2 MB. Raise it:

```bash
cat > /usr/local/etc/php/8.2/conf.d/99-potvms.ini <<'EOF'
upload_max_filesize = 10M
post_max_size = 12M
memory_limit = 512M
EOF
php -i | grep upload_max_filesize   # shows 10M
```

## 4. MariaDB 10.11 (the database)

```bash
brew install mariadb@10.11
echo 'export PATH="/usr/local/opt/mariadb@10.11/bin:$PATH"' >> ~/.zshrc
source ~/.zshrc

brew services start mariadb@10.11   # runs now and at every login
mariadb --version                   # 10.11.x
```

Other service commands:

```bash
brew services list                  # is it running?
brew services stop mariadb@10.11    # stop
```

Homebrew's `root` user can only log in through the local socket, but PHP connects over TCP. Create a password user for the app. This broad grant is fine on a development machine, because the tests and restore tool create their own databases.

```bash
sudo mariadb -u root <<'SQL'
CREATE USER IF NOT EXISTS 'potvms'@'localhost' IDENTIFIED BY 'potvms-dev';
CREATE USER IF NOT EXISTS 'potvms'@'127.0.0.1' IDENTIFIED BY 'potvms-dev';
GRANT ALL PRIVILEGES ON *.* TO 'potvms'@'localhost';
GRANT ALL PRIVILEGES ON *.* TO 'potvms'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

mariadb -h 127.0.0.1 -u potvms -ppotvms-dev -e "SELECT VERSION();"   # test the login
```

## 5. Composer

Install Composer with its own installer. `brew install composer` would pull in a newer PHP next to 8.2.

```bash
cd ~
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php composer-setup.php
sudo mv composer.phar /usr/local/bin/composer
rm composer-setup.php
composer --version
```

## 6. Set up the project

```bash
cd ~/path/to/POTVMS          # the project folder (copy it over or git clone it)
composer install
php bin/generate-keys.php    # creates config/env.php with a fresh APP_KEY and HASH_PEPPER
```

Open `config/env.php` and set these lines:

```php
'DB_HOST' => '127.0.0.1',
'DB_PORT' => 3306,
'DB_USER' => 'potvms',
'DB_PASSWORD' => 'potvms-dev',
'MYSQLDUMP_PATH' => '/usr/local/opt/mariadb@10.11/bin/mysqldump',
'MYSQL_PATH' => '/usr/local/opt/mariadb@10.11/bin/mysql',
'MAIL_DRIVER' => 'log',      // or 'smtp' with your MAIL_* settings; never commit MAIL_PASSWORD
```

> If you copied `config/env.php` over from Windows, change only the lines above and keep its keys. It is git-ignored and holds secrets, so don't share it.

Create the database, load the demo data and check that everything is up:

```bash
php database/migrate.php --create-database
php database/seed.php          # demo accounts; prints the password Demo-Pass-2026
php bin/smoke-test.php         # must end with a pass
```

## 7. Run it

Open **two Terminal tabs** in the project folder.

```bash
# Tab 1: the website
php -S localhost:8000 -t public public/index.php
```

```bash
# Tab 2: the background worker (always needed: registrations, password resets and email)
php bin/worker.php
```

Open **http://localhost:8000**. Every demo account's password is `Demo-Pass-2026`, for example `admin@potvms.test`, `landlord@kopje.test` or `tendai@potvms.test`. Choose the matching role on the sign-in form.

Next time you only need tab 1 and tab 2. MariaDB starts on its own at login.

## 8. Optional: quality checks

```bash
php bin/lint.php
vendor/bin/phpcs
vendor/bin/phpunit --testsuite Unit,Feature
php bin/smoke-test.php
```

## Troubleshooting

| Message | Fix |
|---|---|
| `php -v` shows a version other than 8.2 | Run `which php`: it must be `/usr/local/opt/php@8.2/bin/php`. Re-run `source ~/.zshrc`, or open a new Terminal. |
| `SQLSTATE[HY000] [2002] Connection refused` | MariaDB is not running. Run `brew services start mariadb@10.11`. |
| `SQLSTATE[HY000] [1045] Access denied` | `DB_USER`/`DB_PASSWORD` in `config/env.php` don't match step 4. |
| `config/env.php is missing` | Run `php bin/generate-keys.php`. |
| `Address already in use` on port 8000 | Use another port, `php -S localhost:8080 -t public public/index.php`, and set `'APP_URL' => 'http://localhost:8080'`. |
| A registration never turns into an account | The worker (tab 2) isn't running. |
| `bin/snapshot.php` (dev screenshots) says "No Chrome/Edge found" | Install Google Chrome in /Applications. The tool looks for Chrome, Edge or Chromium there. |
| An upload fails with "file too large" | Redo the `99-potvms.ini` step in section 3, then restart tab 1. |
