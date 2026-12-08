-- Certificates module (§5.6): a certificate certifies what was true when it was issued.
-- Until now the PDF, the holder's and the administrator's screens and the Level 2 result read
-- the address, city, unit and holder name live from properties / units / tenant_profiles, so a
-- later edit silently changed what an already-issued certificate appeared to certify.
-- These columns freeze those values at issue time (CertificateService::issueForRequest).
-- The address and name stay encrypted (AES-256-GCM, same key): values are copied as stored.
-- Additive, nullable columns and a multi-table UPDATE: compatible with MySQL 8.0 and MariaDB 10.4.

ALTER TABLE certificates
    ADD COLUMN certified_address_encrypted TEXT NULL COMMENT 'street address as certified at issue (ciphertext copied from properties.address_encrypted)',
    ADD COLUMN certified_city VARCHAR(80) NULL COMMENT 'city as certified at issue',
    ADD COLUMN certified_unit_label VARCHAR(40) NULL COMMENT 'unit label as certified at issue; NULL for a whole-property tenancy',
    ADD COLUMN holder_name_encrypted TEXT NULL COMMENT 'holder full name as certified at issue (ciphertext copied from tenant_profiles.full_name_encrypted)';

-- Backfill certificates issued before this migration from the current joins (the best record
-- available). Setting updated_at to itself keeps the rows' last-change time; the status is not
-- touched, so the trg_certificates_status_final trigger (migration 131) does not object.
UPDATE certificates c
  JOIN tenancies t ON t.id = c.tenancy_id
  JOIN properties p ON p.id = t.property_id
  LEFT JOIN units u ON u.id = t.unit_id
  JOIN tenant_profiles tp ON tp.id = c.tenant_profile_id
   SET c.certified_address_encrypted = p.address_encrypted,
       c.certified_city = p.city,
       c.certified_unit_label = u.label,
       c.holder_name_encrypted = tp.full_name_encrypted,
       c.updated_at = c.updated_at
 WHERE c.certified_address_encrypted IS NULL;
