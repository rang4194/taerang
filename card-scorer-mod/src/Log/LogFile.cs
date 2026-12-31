using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Text;
using Godot;
using MegaCrit.Sts2.Core.Map;
using MegaCrit.Sts2.Core.Models;
using MegaCrit.Sts2.Core.Runs;

namespace CardScorer;

// Log files: one file per run in Documents\CardScorer\선택기록. Line 1 is the run (JSON), line 2 the column names, then one line per option.
public static partial class Entry
{
	private static string LogPath(string seed) => Path.Combine(OutDir, "선택기록", $"choices-{seed}.tsv");

	// The sheet script reads values by these names, so new ones can be added without breaking older scripts.
	// turns to cards belong to a fight (FightLog.cs), the three after them to a choice (Held.cs). The other kind leaves them out.
	private const string Columns = "no\tfloor\tkind\toption\tbase\twin\tpicked\tshare\tby\thp\tmaxHp\tgold\tdeck\trelics\tid\teffect\tplace\tturns\thpLost\tpotions\tcards\tdeckCards\trelicNames\tpotionNames";

	// What the option says it does. The event screen has already filled in the numbers.
	private static string EffectOf(Option o)
	{
		try
		{
			if (o.Card != null) return Clean(o.Card.GetDescriptionForPile(MegaCrit.Sts2.Core.Entities.Cards.PileType.None));
			object? item = Get(o.Handle, "A");
			if (item is MegaCrit.Sts2.Core.Entities.Merchant.MerchantRelicEntry relicEntry) item = relicEntry.Model;
			if (item is MegaCrit.Sts2.Core.Entities.Merchant.MerchantPotionEntry potionEntry) item = potionEntry.Model;
			return item switch
			{
				MegaCrit.Sts2.Core.Events.EventOption option => Clean(option.Description.GetFormattedText()) is { Length: > 0 } text ? text
					: option.Relic != null ? Clean(option.Relic.DynamicEventDescription.GetFormattedText()) : "",
				RelicModel relic => Clean(relic.DynamicDescription.GetFormattedText()),
				PotionModel potion => Clean(potion.DynamicDescription.GetFormattedText()),
				_ => ""
			};
		}
		catch (Exception e)
		{
			GD.Print("CardScorer: no effect text: " + e.Message);
			return "";
		}
	}

	// The kind of map point the choice was made on, in the words AIow uses for map choices.
	private static string PlaceName(RunState run) => run.CurrentMapPoint?.PointType switch
	{
		MapPointType.Monster => "적",
		MapPointType.Elite => "엘리트",
		MapPointType.Boss => "보스",
		MapPointType.Shop => "상인",
		MapPointType.RestSite => "휴식",
		MapPointType.Treasure => "보물",
		MapPointType.Unknown => "미지",
		MapPointType.Ancient => "고대의 존재",
		_ => ""
	};

	// Logs started by an older version get the new column names, so the values land under the right ones.
	private static void UpdateColumns(string path)
	{
		string[] lines = File.ReadAllLines(path);
		if (lines.Length < 2 || lines[1] == Columns) return;
		lines[1] = Columns;
		File.WriteAllText(path, string.Join("\n", lines) + "\n", new UTF8Encoding(true));
	}

	private static void StartLog(string path, bool byAi, string seed, string character, int ascension, string act1)
	{
		Directory.CreateDirectory(Path.GetDirectoryName(path)!);
		if (!File.Exists(path)) File.WriteAllText(path, System.Text.Json.JsonSerializer.Serialize(new Dictionary<string, object>
		{
			["id"] = byAi ? "AI-" + seed : seed, ["ai"] = byAi, ["pc"] = SenderName(), ["character"] = CharacterName(character), ["time"] = DateTime.Now.ToString("yy-MM-dd HH.mm", CultureInfo.InvariantCulture), ["ascension"] = ascension, ["act1"] = act1
		}) + "\n" + Columns + "\n", new UTF8Encoding(true));
		else UpdateColumns(path);
	}

	private static int NextNumber(string path) => File.ReadLines(path).Skip(2).Select(l => l.Split((char)9)[0]).Distinct().Count() + 1;

	private static void AppendLog(string path, IEnumerable<string> lines) => File.AppendAllText(path, string.Join("\n", lines) + "\n", new UTF8Encoding(false));

	private static void Write(Choice c, HashSet<int> taken, bool byAi)
	{
		if (byAi && !aiLog) return;
		string path = byAi ? AiPath(c.Seed) : LogPath(c.Seed);
		StartLog(path, byAi, c.Seed, c.Character, c.Ascension, c.Act1);
		int number = NextNumber(path);
		static string Number(float value) => ((double)value).ToString("0.00000", CultureInfo.InvariantCulture);
		var lines = c.Options.Select((o, i) => string.Join("\t", number, c.Floor, c.Kind, o.Name, Number(c.Base), o.Win is { } win && float.IsFinite(win) ? Number(win) : "",
			taken.Contains(i) ? "1" : "", Number(o.Share), byAi ? "AI" : "나", c.Hp, c.MaxHp, c.Gold, c.Deck, c.Relics,
			o.Card?.Id.Entry ?? "", EffectOf(o), c.Place));
		AppendLog(path, WithHeld(path, c.Held, lines));
		if (byAi)
		{
			AddToBatch(c.Seed);
			return;
		}
		unsentSeed = c.Seed;
		unsentFloor = c.Floor;
	}
}
