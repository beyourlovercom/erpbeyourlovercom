# Support scheduled worker import recovery

The scheduled worker owns the existing Support archive and has its own protocol
implementation. It must not import the read-sidecar service merely to obtain
the archive, DPAPI entropy label, and mailbox identifier. Mixing the worker's
protocol module with a later service API can break module initialization before
the existing runner opens its count log.

The identity reader uses the same private import-path source and reads only the
literal constants and the known SHA-256 digest of a literal entropy label. It does not execute reader code, access credentials, invoke
IMAP, install a task, or establish another archive. The existing exclusive
archive lease, activation floor, UID/UIDVALIDITY cursor, principal and projection
remain unchanged. Malformed or ambiguous identities fail closed.

Before an authorized production repair, back up the exact existing scheduled
worker file, use a private disposable stage with the actual existing module
paths, verify the imports and identity agreement without invoking main(), then
replace only the import binding and install the reviewed identity helper.
Do not change the schedule, principal, archive, cursor, keys or activation state.
Observe a successful native cycle and count receipt; the presence of a task or
successful import alone is not a production synchronization PASS.
