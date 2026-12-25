' Runs one artisan command with no window, so a scheduled task does not flash a
' console on the screen every minute. Output goes to storage\logs\scheduled-tasks.log.
' Usage: wscript run-hidden.vbs <app folder> <php.exe> <artisan arguments> [tries] [minutes between]
'
' With a number of tries, a command that fails is run again after a wait, until it
' succeeds or the tries are used up: a machine that has just started may run it
' before its database is up. Without one, it runs once.
'
' It ends with the command's own code, and with 3 (path not found) when the folder
' is not there: with no window an error in this file would end as a success.
Set args = WScript.Arguments
Set shell = CreateObject("WScript.Shell")
If Not CreateObject("Scripting.FileSystemObject").FolderExists(args(0)) Then WScript.Quit 3
shell.CurrentDirectory = args(0)
line = "cmd /c """"" & args(1) & """ artisan " & args(2) & " >> storage\logs\scheduled-tasks.log 2>&1"""
tries = 1
wait = 15
If args.Count > 3 Then tries = CInt(args(3))
If args.Count > 4 Then wait = CInt(args(4))
code = shell.Run(line, 0, True)
Do While code <> 0 And tries > 1
    WScript.Sleep wait * 60000
    code = shell.Run(line, 0, True)
    tries = tries - 1
Loop
WScript.Quit code
