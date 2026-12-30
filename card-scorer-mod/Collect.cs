using System.Collections.Generic;
using Godot;
using MegaCrit.Sts2.Core.Nodes.Rooms;
using MegaCrit.Sts2.Core.Runs;
using MegaCrit.Sts2.Core.Saves;
using MegaCrit.Sts2.Core.Settings;

namespace CardScorer;

// Collect mode: on while the auto next run is on. In combat it hides what only costs drawing time: the background,
// the effects and the bodies of the characters. Hidden nodes keep running, so nothing the game waits for changes.
// Health, intents, cards and everything that can be clicked stay visible. Switching the auto next run off shows all of it again.
// Shift+Alt+F3 also uses the game's own instant speed. It is off at start and only kept while collect mode is on.
public static partial class Entry
{
	private const ulong CollectMs = 100;

	private static readonly Dictionary<ulong, CanvasItem> hiddenNodes = new();
	private static bool collecting, instantWanted, instantKeyWasDown;
	private static FastModeType? speedBefore;
	private static Viewport.Msaa msaaBefore;
	private static ulong nextHide;

	private static void CollectTick(ulong time)
	{
		bool down = Input.IsKeyPressed(Key.F3) && Input.IsKeyPressed(Key.Shift) && Input.IsKeyPressed(Key.Alt) && !Input.IsKeyPressed(Key.Ctrl);
		if (down && !instantKeyWasDown && !off)
		{
			instantWanted = !instantWanted;
			Say(instantWanted ? "즉시 진행 켜짐: 자동 다음 판이 켜져 있는 동안 적용돼요." : "즉시 진행 꺼짐", 6);
		}
		instantKeyWasDown = down;

		bool on = autoRun && !off;
		if (on != collecting) SwitchCollect(on);
		UseInstant(on && instantWanted);
		if (!on || time < nextHide) return;
		nextHide = time + CollectMs;
		if (NCombatRoom.Instance is not { } room || !GodotObject.IsInstanceValid(room)) return;
		Hide(room.Background);
		Hide(room.CombatVfxContainer);
		Hide(room.BackCombatVfxContainer);
		foreach (var creature in room.CreatureNodes)
			if (GodotObject.IsInstanceValid(creature)) Hide(creature.Visuals);
	}

	private static void SwitchCollect(bool on)
	{
		collecting = on;
		Window root = ((SceneTree)Engine.GetMainLoop()).Root;
		if (on)
		{
			msaaBefore = root.Msaa2D;
			root.Msaa2D = Viewport.Msaa.Disabled;
		}
		else
		{
			root.Msaa2D = msaaBefore;
			foreach (CanvasItem node in hiddenNodes.Values)
				if (GodotObject.IsInstanceValid(node)) node.Visible = true;
			hiddenNodes.Clear();
		}
		GD.Print("CardScorer: collect mode " + (on ? "on" : "off"));
	}

	// Only what was visible is hidden, so only that is shown again.
	private static void Hide(CanvasItem? node)
	{
		if (node == null || !GodotObject.IsInstanceValid(node) || !node.Visible) return;
		if (hiddenNodes.Count > 200)
			foreach (var (id, old) in new List<KeyValuePair<ulong, CanvasItem>>(hiddenNodes))
				if (!GodotObject.IsInstanceValid(old)) hiddenNodes.Remove(id);
		node.Visible = false;
		hiddenNodes[node.GetInstanceId()] = node;
	}

	private static void UseInstant(bool on)
	{
		if (on == speedBefore.HasValue || !SaveManager.Instance.IsPrefsLoaded) return;
		PrefsSave prefs = SaveManager.Instance.PrefsSave;
		if (on)
		{
			speedBefore = prefs.FastMode;
			prefs.FastMode = FastModeType.Instant;
		}
		else
		{
			prefs.FastMode = speedBefore!.Value;
			speedBefore = null;
		}
		GD.Print("CardScorer: speed " + prefs.FastMode);
	}

	// The game writes its settings when it quits. The speed the user chose must be the one that is kept.
	private static void BeforePrefsSaved()
	{
		if (speedBefore is { } speed) SaveManager.Instance.PrefsSave.FastMode = speed;
	}

	private static void AfterPrefsSaved()
	{
		if (speedBefore != null) SaveManager.Instance.PrefsSave.FastMode = FastModeType.Instant;
	}
}
