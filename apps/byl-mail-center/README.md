# BYL Mail Center — M1 isolated contract foundation
This code is a synthetic development foundation, not a deployable service. It runs only in an explicitly supplied independent directory. No ERP DB connection, production credentials, network listener or SMTP/IMAP client. Use Python's standard library for the small disposable proof; production runtime, database, encryption, key management, backup, service identity, resource isolation and service deployment remain gated.

Run: `python3 -m unittest discover -s tests -v` from this directory. Tests use temporary directories and synthetic actors/mailboxes only.

The store proves durable scoped enqueue with synthetic payload, transaction-based claims, ambiguous recovery without requeue, UID epoch uniqueness and independent attachment storage/integrity. A future authenticated service must supply trusted actor and enforce ERP business permissions, secure credentials, encrypted data and full MIME/message/thread handling. Do not use these local APIs as an authenticated HTTP interface. No Ticket OS or EDM logic.
