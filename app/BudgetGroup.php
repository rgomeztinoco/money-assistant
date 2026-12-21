<?php

namespace App;

enum BudgetGroup: string
{
    case Needs = 'needs';
    case Wants = 'wants';
    case Savings = 'savings';
    case Unclassified = 'unclassified';
}
