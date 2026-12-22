# Support manual sync: existing writer task only

## Contract
- Vita's already authorized Support alias can request the existing physical
  Support INBOX incremental task. No separate archive, new provider poller,
  modification to legacy activation floor or cursor, new sender, mailbox
  permissions, or scheduled task registration. The historical Sent folder and
  Vita's existing outgoing receipt path do not imply Sent IMAP synchronization.
- The signed read-sidecar rechecks the existing actor and archive scope. It
  releases the reader lease before making a fixed Task Scheduler Run call.
  It cannot set task names, commands, credentials or arguments from HTTP.
  Task state is actual Scheduler state; a submitted request is never reported
  as a successful sync before result 0. The existing IgnoreNew policy prevents
  simultaneous writer runs. Browser status polling never triggers provider work.
- The PHP gateway accepts only the exact physical mailbox /sync/inbox endpoint
  for Vita. Signed settings attest task availability; other Support readers
  remain read-only. The existing task retains the current 5-minute cadence,
  exact action and owner identity.

## Release gate (separate from automatic startup recovery)
1. Confirm the independent scheduled writer import repair and a real successful
   automatic cycle first. Do not reset archive/cursor/activation or send a test
   email merely to validate the task.
2. Prepare the exact reader-runtime overlay in a private disposable stage;
   validate real installed task metadata read-only and synthetic task calls.
   The reviewed task name, one exact interpreter/launcher action, existing writer
   identity, 5-minute repetition and IgnoreNew must still match.
3. The existing dedicated Support reader service identity needs **only**
   Read+Execute on the existing named Task Scheduler task. If not already
   present, this is a separate exact Owner-approved release operation.
   Use IRegisteredTask.SetSecurityDescriptor with the previous DACL preserved,
   verify the new ACE is only for the existing dedicated service SID, and ensure
   there is no write, delete, owner, DACL or broader OS/task-folder/archive
   permission grant. Keep the original descriptor in a restricted rollback file.
   Preserve task definition, schedule, principal, action, run level and flags.
4. Back up exact existing reader runtime files. Release only the reviewed
   bridge and adapter patches, then controlled reload of the existing reader
   service if required; never restart host/DC/Chrome, the generic mail service,
   the writer task, or Vita SMTP service. Verify its signed settings capability
   and GET status for the actual scoped Vita account. Unauthorized actors and
   Sent remain rejected. A capability failure leaves the button disabled.
5. ERP cumulative incremental release from latest active production, final
   build/tab verifier and authorization; actual live user test/readback of the
   one manual task request and next real task result. No duplicate invocation,
   no message sends, no data overwrite. Do not claim success from UI alone.

Rollback removes only the new bridge/reader overlay and restores the exact
prior task DACL and ERP release pointer, preserving the repaired automatic
schedule, archive, and cursor. Never directly grant archive writes to a reader.
