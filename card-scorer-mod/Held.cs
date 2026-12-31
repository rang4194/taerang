using System;
using System.Collections.Generic;
using System.Linq;
using Godot;
using MegaCrit.Sts2.Core.Entities.Cards;
using MegaCrit.Sts2.Core.Entities.Players;
using MegaCrit.Sts2.Core.Models;

namespace CardScorer;

// What the player held when a choice came up: the deck without the basic Strikes and Defends (other starting cards are kept),
// the relics and the potions. They change rarely, so a log only gets them when they differ from the last ones written there,
// and only on the first line of the choice. The sheet script fills in the rest.
public static partial class Entry
{
	private sealed record Held(string Deck, string Relics, string Potions);

	private const string Nothing = "없음";

	private static readonly Dictionary<string, Held> lastHeld = new();

	// Twin Strike and the like also carry the Strike tag, but they are not basic.
	private static bool PlainCard(CardModel card) => card.Rarity == CardRarity.Basic && card.Tags.Any(t => t is CardTag.Strike or CardTag.Defend);

	// Without these the choice itself is still worth logging.
	private static Held HeldBy(Player me)
	{
		string Read(Func<IEnumerable<string>> names)
		{
			try { return string.Join(" / ", names().Select(Clean).GroupBy(n => n).Select(g => g.Count() > 1 ? $"{g.Key} x{g.Count()}" : g.Key)) is { Length: > 0 } text ? text : Nothing; }
			catch (Exception e)
			{
				GD.Print("CardScorer: held items not read: " + e.Message);
				return "";
			}
		}
		return new Held(
			Read(() => me.Deck.Cards.Where(c => !PlainCard(c)).Select(c => c.Title)),
			Read(() => me.Relics.Select(r => r.Title.GetFormattedText())),
			Read(() => me.PotionSlots.Where(p => p != null).Select(p => p!.Title.GetFormattedText())));
	}

	private static IEnumerable<string> WithHeld(string path, Held now, IEnumerable<string> lines)
	{
		Held? last = lastHeld.GetValueOrDefault(path);
		lastHeld[path] = now;
		static string Changed(string value, string? before) => value == before ? "" : value;
		// Four empty values for the columns of a fight.
		string held = "\t\t\t\t\t" + string.Join("\t", Changed(now.Deck, last?.Deck), Changed(now.Relics, last?.Relics), Changed(now.Potions, last?.Potions));
		return lines.Select((line, i) => i == 0 ? line + held : line);
	}
}
