using System.Collections.Generic;
using Godot;
using MegaCrit.Sts2.Core.Nodes.Rooms;

namespace CardScorer;

// Less motion (Ctrl+Alt+F3): hides what moves in combat, the background, the effects and the bodies of the characters.
// Hidden nodes keep running, so nothing the game waits for changes. Health, intents, cards and everything that can be
// clicked stay visible. The auto next run switches it on and off along with itself; the key changes only this.
public static partial class Entry
{
	private const ulong HideMs = 100;

	private static readonly Dictionary<ulong, CanvasItem> hiddenNodes = new();
	private static bool lessMotion, hiding, motionKeyWasDown;
	private static Viewport.Msaa msaaBefore;
	private static ulong nextHide;

	private static void MotionTick(ulong time)
	{
		bool down = Input.IsKeyPressed(Key.F3) && Input.IsKeyPressed(Key.Ctrl) && Input.IsKeyPressed(Key.Alt) && !Input.IsKeyPressed(Key.Shift);
		if (down && !motionKeyWasDown && !off) ToggleLessMotion();
		motionKeyWasDown = down;

		bool on = lessMotion && !off;
		if (on != hiding) SwitchHiding(on);
		if (!on || time < nextHide) return;
		nextHide = time + HideMs;
		if (NCombatRoom.Instance is not { } room || !GodotObject.IsInstanceValid(room)) return;
		Hide(room.Background);
		Hide(room.CombatVfxContainer);
		Hide(room.BackCombatVfxContainer);
		foreach (var creature in room.CreatureNodes)
			if (GodotObject.IsInstanceValid(creature)) Hide(creature.Visuals);
	}

	private static void ToggleLessMotion()
	{
		lessMotion = !lessMotion;
		Say(lessMotion ? "움직임 최소화 켜짐: 전투 배경·이펙트·캐릭터를 숨겨요. (Ctrl+Alt+F3: 끄기)" : "움직임 최소화 꺼짐", 6);
	}

	private static void SwitchHiding(bool on)
	{
		hiding = on;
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
		GD.Print("CardScorer: less motion " + (on ? "on" : "off"));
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
}
