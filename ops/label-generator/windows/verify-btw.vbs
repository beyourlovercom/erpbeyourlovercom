Option Explicit
On Error Resume Next
Dim app, format, pageSetup, code, versionText, width, height, valid
If WScript.Arguments.Count <> 1 Then WScript.Quit 2
Err.Clear
Set app = CreateObject("BarTender.Application")
If Err.Number <> 0 Or app Is Nothing Then
  WScript.Echo "BT_ERROR stage=verify_create code=" & Err.Number
  WScript.Quit 10
End If
app.Visible = False
Err.Clear
Set format = app.Formats.Open(WScript.Arguments(0), False, "")
code = Err.Number
If code <> 0 Or format Is Nothing Then
  WScript.Echo "BT_ERROR stage=reopen_output code=" & code
  app.Quit 1
  WScript.Quit 16
End If
Err.Clear
Set pageSetup = format.PageSetup
width = pageSetup.LabelWidth(3)
height = pageSetup.LabelHeight(3)
valid = pageSetup.Valid
code = Err.Number
versionText = app.Version
Set pageSetup = Nothing
format.Close 1
Set format = Nothing
app.Quit 1
Set app = Nothing
If code <> 0 Or Abs(width - 50) > 0.05 Or Abs(height - 30) > 0.05 Or Not valid Then
  WScript.Echo "BT_ERROR stage=verify_dimensions code=" & code
  WScript.Quit 17
End If
WScript.Echo "BT_OK version=" & versionText & " compatible=9.4 label_mm=" & width & "x" & height
WScript.Quit 0
