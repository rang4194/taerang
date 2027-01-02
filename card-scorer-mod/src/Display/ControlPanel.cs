using System;
using System.Collections.Generic;
using Godot;

namespace CardScorer;

// Control panel (F8): every switch of the mod, as buttons. Drag it anywhere by its background.
// The buttons never take the keyboard focus, so the game's own keys keep working while it is open.
public static partial class Entry
{
	private const ulong PanelMs = 200;
	private static readonly Color OnColor = new("2f7d4f"), OffColor = new("4a4a55"), StopColor = new("9a3b3b");

	private static CanvasLayer? panelLayer;
	private static Label? panelNote;
	private static readonly List<(Button Button, Func<(string Text, Color Color, bool Enabled)> Look)> panelButtons = new();
	private static ulong nextPanelLook;
	private static bool panelBroken;
	private static string lastSent = "아직 없음";

	private static void PanelTick(ulong time, bool f8)
	{
		if (f8 && !panelBroken) SwitchPanel();
		if (panelLayer is not { Visible: true } || !GodotObject.IsInstanceValid(panelLayer) || time < nextPanelLook) return;
		nextPanelLook = time + PanelMs;
		RefreshPanel();
	}

	private static void SwitchPanel()
	{
		if (panelLayer == null || !GodotObject.IsInstanceValid(panelLayer))
		{
			panelBroken = true;
			BuildPanel();
			panelBroken = false;
		}
		else panelLayer.Visible = !panelLayer.Visible;
		nextPanelLook = 0;
	}

	private static void BuildPanel()
	{
		panelButtons.Clear();
		var box = new VBoxContainer { MouseFilter = Control.MouseFilterEnum.Ignore };
		box.AddThemeConstantOverride("separation", 6);
		var top = new HBoxContainer { MouseFilter = Control.MouseFilterEnum.Ignore };
		top.AddChild(Text("Card Scorer", 26, Colors.White));
		top.AddChild(new Control { SizeFlagsHorizontal = Control.SizeFlags.ExpandFill, MouseFilter = Control.MouseFilterEnum.Ignore });
		top.AddChild(PanelButton(44, () => panelLayer!.Visible = false, () => ("닫기 (F8)", OffColor, true)));
		box.AddChild(top);

		box.AddChild(PanelButton(64, () => { if (Collecting) StopCollecting(); else StartCollecting(); }, () =>
			Collecting ? ("■  AI 자동 수집 멈추기", StopColor, true)
			: off ? ("기록이 꺼져 있어요", OffColor, false)
			: RunReady ? ("▶  AI 자동 수집 시작", OnColor, true) : ("▶  판을 시작하면 누를 수 있어요", OffColor, false)));
		box.AddChild(Switch("AI 플레이", () => AiWanted, () => ToggleAiPlay(), () => !off && (AiWanted || RunReady)));
		box.AddChild(Switch("자동 다음 판", () => autoRun, ToggleAutoRun, () => !off));
		box.AddChild(PanelButton(50, ToggleLessMotion, () => (lessMotion ? "움직임 최소화:  켜짐 (눌러서 다시 보기)" : "움직임 최소화:  꺼짐", lessMotion ? OnColor : OffColor, !off)));
		box.AddChild(Switch("기록하고 시트로 보내기", () => !off, Toggle, () => true));
		box.AddChild(PanelButton(50, ToggleUndo, () => undoManager == null ? ("되돌리기 모드:  없음", OffColor, false)
			: ("되돌리기 모드:  " + (undoOff ? "꺼짐" : "켜짐"), undoOff ? OffColor : OnColor, CanSwitchUndo)));
		box.AddChild(Switch("아래 속도 설정", () => speedOn, ToggleSpeed, () => !off));
		box.AddChild(Stepper(0, value => $"게임 속도:  {value}배"));
		box.AddChild(Stepper(1, value => $"대기 속도 (전투):  {value}배"));
		box.AddChild(Stepper(2, value => $"대기 속도 (비전투):  {value}배"));
		box.AddChild(Stepper(3, value => $"딜레이 (전투):  {value}ms"));
		box.AddChild(Stepper(4, value => $"딜레이 (비전투):  {value}ms"));
		box.AddChild(PanelButton(44, () => ChangeSpeed(Skip, speeds[Skip] > 0f ? -1 : 1), () =>
			("카드 연출 기다림 없애기:  " + (speeds[Skip] > 0f ? "켜짐" : "꺼짐"), OwnSpeed && speeds[Skip] > 0f ? OnColor : OffColor, true)));
		panelNote = Text("", 18, new Color("c8c8d0"));
		box.AddChild(panelNote);

		var style = new StyleBoxFlat { BgColor = new Color(0.09f, 0.09f, 0.12f, 0.95f), BorderColor = new Color("6b6b7a") };
		style.SetBorderWidthAll(2);
		style.SetCornerRadiusAll(12);
		style.SetContentMarginAll(18);
		var panel = new PanelContainer { Position = new Vector2(40f, 200f), CustomMinimumSize = new Vector2(460f, 0f), MouseFilter = Control.MouseFilterEnum.Stop };
		panel.AddThemeStyleboxOverride("panel", style);
		panel.GuiInput += input =>
		{
			if (input is not InputEventMouseMotion { ButtonMask: MouseButtonMask.Left } move) return;
			Vector2 room = panel.GetViewportRect().Size - panel.Size;
			panel.Position = (panel.Position + move.Relative).Clamp(Vector2.Zero, room.Max(Vector2.Zero));
		};
		panel.AddChild(box);
		panelLayer = new CanvasLayer { Layer = 119 };
		panelLayer.AddChild(panel);
		RefreshPanel();
		((SceneTree)Engine.GetMainLoop()).Root.AddChild(panelLayer);
	}

	private static void RefreshPanel()
	{
		foreach (var (button, look) in panelButtons)
		{
			var (text, color, enabled) = look();
			if (button.Text != text) button.Text = text;
			if (button.Disabled == enabled) button.Disabled = !enabled;
			if (button.GetMeta("color", Colors.Transparent).AsColor() != color) Paint(button, color);
		}
		string note = $"보낼 AI 기록: {Batch.Count + inFlight.Length}판\n마지막 전송: {lastSent}";
		if (panelNote!.Text != note) panelNote.Text = note;
	}

	private static Button Switch(string name, Func<bool> on, Action press, Func<bool> enabled) =>
		PanelButton(50, press, () => (name + (on() ? ":  켜짐" : ":  꺼짐"), on() ? OnColor : OffColor, enabled()));

	private static HBoxContainer Stepper(int which, Func<float, string> value)
	{
		var row = new HBoxContainer { MouseFilter = Control.MouseFilterEnum.Ignore };
		row.AddThemeConstantOverride("separation", 8);
		Button lower = PanelButton(44, () => ChangeSpeed(which, -1), () => ("−", OffColor, CanChange(which, -1)));
		Button middle = PanelButton(44, () => { }, () => (value(speeds[which]), OwnSpeed ? OnColor : OffColor, true));
		Button raise = PanelButton(44, () => ChangeSpeed(which, 1), () => ("+", OffColor, CanChange(which, 1)));
		lower.CustomMinimumSize = raise.CustomMinimumSize = new Vector2(56f, 44f);
		middle.SizeFlagsHorizontal = Control.SizeFlags.ExpandFill;
		middle.MouseFilter = Control.MouseFilterEnum.Ignore;
		row.AddChild(lower);
		row.AddChild(middle);
		row.AddChild(raise);
		return row;
	}

	private static Button PanelButton(float height, Action press, Func<(string, Color, bool)> look)
	{
		var button = new Button { CustomMinimumSize = new Vector2(0f, height), FocusMode = Control.FocusModeEnum.None };
		button.AddThemeFontSizeOverride("font_size", 22);
		button.Pressed += () => Safely(() =>
		{
			press();
			nextPanelLook = 0;
		});
		panelButtons.Add((button, look));
		return button;
	}

	private static void Paint(Button button, Color color)
	{
		button.SetMeta("color", color);
		foreach (var (state, shade) in new[] { ("normal", color), ("hover", color.Lightened(0.15f)), ("pressed", color.Darkened(0.2f)), ("disabled", color.Darkened(0.35f)) })
		{
			var style = new StyleBoxFlat { BgColor = shade };
			style.SetCornerRadiusAll(8);
			style.SetContentMarginAll(8);
			button.AddThemeStyleboxOverride(state, style);
		}
	}

	private static Label Text(string text, int size, Color color)
	{
		var label = new Label { Text = text, MouseFilter = Control.MouseFilterEnum.Ignore };
		label.AddThemeFontSizeOverride("font_size", size);
		label.AddThemeColorOverride("font_color", color);
		return label;
	}

	private static bool Collecting => autoRun && AiWanted && !off;

	private static void StartCollecting()
	{
		if (!autoRun) ToggleAutoRun();
		if (!lessMotion) ToggleLessMotion();
		if (!speedOn) ToggleSpeed();
		if (!AiWanted) SwitchAiOn();
		Say("AI 자동 수집 시작: 판이 끝나면 새 판을 이어서 해요. (F8: 버튼 창)", 6);
	}

	private static void StopCollecting()
	{
		if (autoRun) ToggleAutoRun();
		if (AiWanted) ToggleAiPlay();
		Say("AI 자동 수집을 멈췄어요. 이제 직접 플레이할 수 있어요." + (speedOn ? " 속도 설정은 켜져 있어요. (F8에서 끄기)" : ""), 6);
	}
}
