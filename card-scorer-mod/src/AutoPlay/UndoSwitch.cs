using System;
using System.IO;
using System.Linq;
using System.Reflection;
using Godot;
using HarmonyLib;

namespace CardScorer;

// Switches the Undo And Restart mod off without leaving the game. That mod takes a snapshot of the fight for every card,
// and reading the animations for one has crashed the game during long AI sessions. While it is off it takes no
// snapshots and shows no undo buttons. Its floor restart takes none, so that keeps working.
// The choice is kept in a file, so it also holds the next time the game starts.
public static partial class Entry
{
	private static Type? undoManager;
	private static bool undoOff;

	private static string UndoPath => Path.Combine(OutDir, "되돌리기.txt");

	private static void WatchUndo(Harmony harmony, Func<string, HarmonyMethod> mine)
	{
		// The mod comes as two builds with the same type names. Only the one in use has its own patches.
		Assembly? undo = AppDomain.CurrentDomain.GetAssemblies().FirstOrDefault(a => a.GetName().Name is "UndoAndRestart" or "UndoAndRestart.Beta"
			&& a.GetType("UndoAndRestartCode.MainFile")?.GetField("_harmony", Any)?.GetValue(null) != null);
		if (undo == null) return;
		Type manager = undo.GetType("UndoAndRestartCode.UndoRedoManager", throwOnError: true)!;
		harmony.Patch(manager.GetMethod("Capture", Any)!, prefix: mine(nameof(NoSnapshot)));
		foreach (string name in new[] { "CaptureCardChoiceReplayBaseSnapshot", "CaptureBeforeAction", "OnPlayerTurnStarted", "RequestPlayerControlReadyCapture", "RequestMove", "RequestRestore" })
			harmony.Patch(manager.GetMethod(name, Any)!, prefix: mine(nameof(UndoAllowed)));
		harmony.Patch(undo.GetType("UndoAndRestartCode.ScreenButtonsOverlay", throwOnError: true)!.GetMethod("ShouldShow", Any)!, postfix: mine(nameof(HideUndo)));
		harmony.Patch(undo.GetType("UndoAndRestartCode.ActionHistoryOverlay", throwOnError: true)!.GetMethod("ShouldShowOverlay", Any)!, postfix: mine(nameof(HideUndo)));
		undoOff = File.Exists(UndoPath) && File.ReadAllText(UndoPath).Trim() == "꺼짐";
		undoManager = manager;
		GD.Print("CardScorer: undo mod found, " + (undoOff ? "off" : "on"));
	}

	private static bool NoSnapshot(ref int __result)
	{
		if (undoOff) __result = -1;
		return !undoOff;
	}

	private static bool UndoAllowed() => !undoOff;

	private static void HideUndo(ref bool __result)
	{
		if (undoOff) __result = false;
	}

	// Not in the middle of an undo: the fight would be left half restored.
	private static bool CanSwitchUndo => undoManager != null && !(bool)undoManager.GetProperty("IsNavigationInProgress", Any)!.GetValue(null)!;

	private static void ToggleUndo()
	{
		if (!CanSwitchUndo) return;
		undoOff = !undoOff;
		// Forgets the snapshots so far and redraws its buttons. Switched on again, it starts with the next card.
		undoManager!.GetMethod("Reset", Any)!.Invoke(null, null);
		Directory.CreateDirectory(OutDir);
		File.WriteAllText(UndoPath, undoOff ? "꺼짐" : "켜짐");
		GD.Print("CardScorer: undo mod " + (undoOff ? "off" : "on"));
		Say(undoOff ? "되돌리기 모드 꺼짐: 전투 상태를 저장하지 않아요." : "되돌리기 모드 켜짐: 다음 카드부터 되돌릴 수 있어요.", 5);
	}
}
