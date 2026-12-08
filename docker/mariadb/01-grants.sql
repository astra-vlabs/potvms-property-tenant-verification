-- Docker only (runs once, when the database volume is first created).
-- The app user may create databases: the test suites create potvms_test*, and bin/restore.php
-- restores into scratch databases. Two integration tests also read the server's PROCESSLIST.
GRANT ALL PRIVILEGES ON *.* TO 'potvms'@'%';
FLUSH PRIVILEGES;
